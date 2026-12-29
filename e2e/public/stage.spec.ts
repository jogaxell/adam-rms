import { expect, test } from "@playwright/test";
import { blockOtherSites } from "../offline";

/** The login pages' moving heads carry on where they are when switching between logging in and signing up */
const heads = () => [...document.querySelectorAll(".stage-head")].map((head) => {
  const animation = head.getAnimations()[0];
  // Where the swing is in its cycle: there and back
  const { duration } = animation.effect!.getComputedTiming();
  const cycle = 2 * Number(duration);
  const delay = parseFloat((head as HTMLElement).style.animationDelay);
  return { cycle, offset: (((Number(animation.currentTime) - delay - Date.now()) % cycle) + cycle) % cycle };
});

test("the beams run by the clock, not from the start of the page", async ({ page }) => {
  await blockOtherSites(page.context());
  for (const url of ["/login/", "/login/?signup", "/login/?magiclink"]) {
    await page.goto(url);
    await page.waitForTimeout(300);
    const found = await page.evaluate(heads);
    expect(found.length).toBe(5);
    for (const { cycle, offset } of found) expect(Math.min(offset, cycle - offset), url).toBeLessThan(1000);
  }
});

test("with reduced motion the heads stand still", async ({ page }) => {
  await blockOtherSites(page.context());
  await page.emulateMedia({ reducedMotion: "reduce" });
  await page.goto("/login/");
  expect(await page.evaluate(() => document.querySelector(".stage-head")!.getAnimations().length)).toBe(0);
});
