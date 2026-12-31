import { blockOtherSites } from "../offline";
import { login } from "../fixtures";
import { BASE_URL } from "../env";
import { dbQuery, expect, newSession, seedTenants, test, type Session } from "../tenants";

/**
 * Editing and deleting comments (fork): quick comments on projects and messages on maintenance jobs. Authors change
 * their own, whoever manages the project or job can delete others', and the earlier text is kept.
 */

test.beforeEach(() => {
  seedTenants();
});

const history = (table: string, id: number) => dbQuery<{ type: string; text: string }>("SELECT auditLog_actionType type, auditLog_actionData text FROM auditLog WHERE auditLog_actionTable = ? AND auditLog_targetID = ? ORDER BY auditLog_id DESC", [table, id]);
const comment = (id: number) => dbQuery<{ text: string; deleted: number }>("SELECT auditLog_actionData text, auditLog_deleted deleted FROM auditLog WHERE auditLog_id = ?", [id])[0];
const messageRow = (id: number) => dbQuery<{ text: string; deleted: number }>("SELECT maintenanceJobsMessages_text text, maintenanceJobsMessages_deleted deleted FROM maintenanceJobsMessages WHERE maintenanceJobsMessages_id = ?", [id])[0];
const newest = (projectId: number) => dbQuery<{ id: number }>("SELECT MAX(auditLog_id) id FROM auditLog WHERE projects_id = ? AND auditLog_actionType = 'QUICKCOMMENT'", [projectId])[0].id;
const call = (session: Session, endpoint: string, params: Record<string, string | number>) => session.api(endpoint, params).then((r) => r.json);

test("an author edits and deletes their own project comment, and its history is kept", async ({ asA, asLimitedA, tenants: { a } }) => {
  await call(asLimitedA, "/api/projects/newQuickComment.php", { projects_id: a.projectId, text: "<p>First words</p>" });
  const id = newest(a.projectId);
  // Not even the manager rewrites someone else's words
  expect((await call(asA, "/api/projects/editComment.php", { comment_id: id, text: "Not mine" })).result).toBe(false);
  expect((await call(asLimitedA, "/api/projects/editComment.php", { comment_id: id, text: "<p><br></p>" })).result).toBe(false);
  const edited = await call(asLimitedA, "/api/projects/editComment.php", { comment_id: id, text: '<p>Second words<script>alert(1)</script></p>' });
  expect(edited).toMatchObject({ result: true, response: { text: "<p>Second words</p>" } });
  expect(edited.response.edited.at).toBeTruthy();
  expect(comment(id).text).toBe("<p>Second words</p>");
  expect(history("projectComments", id)).toEqual([{ type: "EDIT-COMMENT", text: "<p>First words</p>" }]);
  const listed = (await call(asA, "/api/projects/getComments.php", { projects_id: a.projectId })).response;
  expect(listed.find((c: any) => c.auditLog_id === id).edited.at).toBe(edited.response.edited.at);

  expect((await call(asLimitedA, "/api/projects/deleteComment.php", { comment_id: id })).result).toBe(true);
  expect(comment(id)).toEqual({ text: "<p>Second words</p>", deleted: 1 });
  expect(history("projectComments", id)[0]).toEqual({ type: "DELETE-COMMENT", text: "<p>Second words</p>" });
  expect((await call(asLimitedA, "/api/projects/editComment.php", { comment_id: id, text: "Back" })).result).toBe(false);
});

test("others' comments and messages can only be deleted with the permission to manage", async ({ asA, asLimitedA, tenants: { a } }) => {
  expect((await call(asLimitedA, "/api/projects/deleteComment.php", { comment_id: a.commentId })).result).toBe(false);
  expect((await call(asLimitedA, "/api/maintenance/job/deleteMessage.php", { message_id: a.maintenanceMessageId })).result).toBe(false);
  expect(comment(a.commentId).deleted).toBe(0);
  expect(messageRow(a.maintenanceMessageId).deleted).toBe(0);
  dbQuery("UPDATE auditLog SET users_userid = ? WHERE auditLog_id = ?", [a.users.limited.id, a.commentId]);
  dbQuery("UPDATE maintenanceJobsMessages SET users_userid = ? WHERE maintenanceJobsMessages_id = ?", [a.users.limited.id, a.maintenanceMessageId]);
  expect((await call(asA, "/api/projects/deleteComment.php", { comment_id: a.commentId })).result).toBe(true);
  expect((await call(asA, "/api/maintenance/job/deleteMessage.php", { message_id: a.maintenanceMessageId })).result).toBe(true);
  expect(comment(a.commentId).deleted).toBe(1);
  expect(messageRow(a.maintenanceMessageId).deleted).toBe(1);
});

test("another business can't touch a comment or a message", async ({ playwright, seeded, tenants: { a, b } }) => {
  const request = await playwright.request.newContext({ baseURL: BASE_URL });
  const asB = await newSession(request, b.users.full.email, seeded.password);
  const before = [comment(a.commentId), messageRow(a.maintenanceMessageId)];
  for (const [endpoint, params] of [
    ["/api/projects/editComment.php", { comment_id: a.commentId, text: "From B" }],
    ["/api/projects/deleteComment.php", { comment_id: a.commentId }],
    ["/api/maintenance/job/editMessage.php", { message_id: a.maintenanceMessageId, text: "From B" }],
    ["/api/maintenance/job/deleteMessage.php", { message_id: a.maintenanceMessageId }],
  ] as const) {
    expect((await call(asB, endpoint, params)).result, endpoint).toBe(false);
  }
  expect([comment(a.commentId), messageRow(a.maintenanceMessageId)]).toEqual(before);
  await request.dispose();
});

test("comments and messages are edited in place and deleted on their pages", async ({ browser, seeded, tenants: { a } }) => {
  const context = await browser.newContext();
  await blockOtherSites(context);
  const page = await context.newPage();
  await login(page, a.users.full.email, seeded.password);

  await page.goto(`/project/?id=${a.projectId}`);
  const shown = page.locator(`[data-comment-id="${a.commentId}"][data-comment-kind="project"]:visible`);
  await shown.hover();
  await shown.getByRole("button", { name: "Edit comment" }).click();
  await shown.locator(".note-editable").fill("Changed on the page");
  await shown.getByRole("button", { name: "Save" }).click();
  await expect(shown.locator(".commentBody")).toHaveText("Changed on the page");
  await expect(shown.locator(".commentEdited")).toHaveAttribute("title", /^Edited .+ by /);
  await page.reload();
  await expect(shown.locator(".commentBody")).toHaveText("Changed on the page");
  await expect(shown.locator(".commentEdited")).toBeVisible();
  await shown.hover();
  await shown.getByRole("button", { name: "Delete comment" }).click();
  await page.locator(".bootbox").getByRole("button", { name: "Delete" }).click();
  await expect(page.locator(`[data-comment-id="${a.commentId}"]`)).toHaveCount(0);

  await page.goto(`/maintenance/job.php?id=${a.maintenanceJobId}`);
  const message = page.locator(`[data-comment-id="${a.maintenanceMessageId}"]`);
  // With the keyboard: the button, Escape, Ctrl+Enter
  await message.getByRole("button", { name: "Edit comment" }).press("Enter");
  await message.locator("textarea").press("Escape");
  await expect(message.locator("textarea")).toHaveCount(0);
  await message.getByRole("button", { name: "Edit comment" }).press("Enter");
  await message.locator("textarea").fill("Line one\n<b>two</b>");
  await message.locator("textarea").press("Control+Enter");
  await expect(message.locator(".commentBody")).toContainText("<b>two</b>");
  await expect(message.locator(".commentEdited")).toBeVisible();
  expect(messageRow(a.maintenanceMessageId).text).toBe("Line one\n<b>two</b>");

  // A message just sent can be changed without reloading
  await page.locator("#sendMessageField").fill("Sent just now");
  await page.locator("#sendMessageField").press("Control+Enter");
  const sent = page.locator(".direct-chat-msg", { hasText: "Sent just now" });
  await sent.hover();
  await sent.getByRole("button", { name: "Delete comment" }).click();
  await page.locator(".bootbox").getByRole("button", { name: "Delete" }).click();
  await expect(sent).toHaveCount(0);
  await context.close();
});
