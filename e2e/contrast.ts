import type { Page } from "@playwright/test";

/**
 * A WCAG text contrast audit of whatever a page is showing: every visible piece of text (and every field's value or
 * placeholder) against the background it actually sits on. Used by authenticated/dark-mode-contrast.spec.ts.
 */
export type Finding = {
  page: string;
  /** Where on the page: "" for the page itself, else the tab, modal or menu that was opened */
  state: string;
  selector: string;
  text: string;
  ratio: number;
  needed: number;
  colour: string;
  background: string;
  /** A Select2 widget: listed, not failed (the shared picker styles those) */
  picker: boolean;
};

/** Runs in the browser. Audits the text under `rootSelector` */
function audit(rootSelector: string) {
  type RGBA = [number, number, number, number];
  const canvas = document.createElement("canvas").getContext("2d", { willReadFrequently: true })!;
  const parsed = new Map<string, RGBA>();
  function parse(colour: string): RGBA {
    let c = parsed.get(colour);
    if (c) return c;
    let m;
    if ((m = colour.match(/^rgba?\(([\d.]+), ?([\d.]+), ?([\d.]+)(?:, ?([\d.]+))?\)$/))) c = [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : +m[4]];
    else if ((m = colour.match(/^color\(srgb ([\d.e-]+) ([\d.e-]+) ([\d.e-]+)(?: \/ ([\d.]+))?\)$/))) c = [+m[1] * 255, +m[2] * 255, +m[3] * 255, m[4] === undefined ? 1 : +m[4]];
    else {
      canvas.clearRect(0, 0, 1, 1);
      canvas.fillStyle = colour;
      canvas.fillRect(0, 0, 1, 1);
      const d = canvas.getImageData(0, 0, 1, 1).data;
      c = [d[0], d[1], d[2], d[3] / 255];
    }
    parsed.set(colour, c);
    return c;
  }
  const over = (top: RGBA, bottom: RGBA): RGBA => [0, 1, 2].map((i) => top[i] * top[3] + bottom[i] * (1 - top[3])).concat(1) as RGBA;
  const mix = (bottom: RGBA, top: RGBA, amount: number) => over([top[0], top[1], top[2], amount], bottom);
  const luminance = (c: RGBA) => {
    const [r, g, b] = [0, 1, 2].map((i) => {
      const v = c[i] / 255;
      return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
  };
  const contrast = (a: RGBA, b: RGBA) => {
    const [x, y] = [luminance(a), luminance(b)].sort((p, q) => q - p);
    return (x + 0.05) / (y + 0.05);
  };
  const hex = (c: RGBA) => "#" + [0, 1, 2].map((i) => Math.round(c[i]).toString(16).padStart(2, "0")).join("");

  /** The text's colour and its background as painted, through every ancestor's background and opacity */
  function painted(element: Element, colour: string) {
    const chain: Element[] = [];
    for (let e: Element | null = element; e; e = e.parentElement) chain.unshift(e);
    const styles = chain.map((e) => getComputedStyle(e));
    const render = (i: number, backdrop: RGBA): [RGBA, RGBA] => {
      const own = parse(styles[i].backgroundColor);
      let background = over(own, backdrop);
      let text: RGBA;
      if (i === chain.length - 1) text = over(parse(colour), background);
      else [text, background] = render(i + 1, background);
      const opacity = +styles[i].opacity;
      return opacity < 1 ? [mix(backdrop, text, opacity), mix(backdrop, background, opacity)] : [text, background];
    };
    // The canvas behind everything is white, or near black where the page says its colour scheme is dark
    const root: RGBA = getComputedStyle(document.documentElement).colorScheme === "dark" ? [18, 18, 18, 1] : [255, 255, 255, 1];
    return render(0, root);
  }

  function selectorOf(element: Element) {
    const parts: string[] = [];
    for (let e: Element | null = element; e && e !== document.body && parts.length < 4; e = e.parentElement) {
      let part = e.tagName.toLowerCase();
      if (e.id && !/\d{3}|select2/.test(e.id)) { parts.unshift(`${part}#${e.id}`); break; }
      part += [...e.classList].slice(0, 4).map((c) => "." + c).join("");
      parts.unshift(part);
    }
    return parts.join(" > ");
  }

  function hidden(element: Element) {
    if (element.closest("script, style, noscript, template, option, .sr-only, :disabled, .disabled, [aria-disabled='true'], .form-check-input:disabled ~ .form-check-label")) return true;
    // Cards being arranged on the dashboard are dimmed on purpose and don't react until "Done"
    if (element.closest(".dashEditing .dashBody")) return true;
    // A label is black on paper drawn as a shape, which has no background colour to find
    if (element.closest(".labelThumb svg, .labelPaper svg, .labelSheet svg, #labelCanvas svg")) return true;
    if (!(element as any).checkVisibility({ opacityProperty: true, visibilityProperty: true })) return true;
    const style = getComputedStyle(element);
    if (parseFloat(style.fontSize) < 1) return true;
    const rect = element.getBoundingClientRect();
    return rect.width < 2 || rect.height < 2 || rect.right < 0 || rect.bottom + window.scrollY < 0;
  }

  const results: { selector: string; text: string; ratio: number; needed: number; colour: string; background: string; picker: boolean }[] = [];
  function check(element: Element, text: string, colour: string) {
    const style = getComputedStyle(element);
    const size = parseFloat(style.fontSize);
    const needed = size >= 24 || (size >= 18.66 && +style.fontWeight >= 700) ? 3 : 4.5;
    const [fg, bg] = painted(element, colour);
    const ratio = contrast(fg, bg);
    if (ratio < needed - 0.02) {
      results.push({
        selector: selectorOf(element), text: text.slice(0, 50), ratio: Math.round(ratio * 100) / 100, needed,
        colour: hex(fg), background: hex(bg), picker: !!element.closest(".select2-container, .select2-dropdown"),
      });
    }
  }

  const root = document.querySelector(rootSelector);
  if (!root) return results;
  const elements = [root, ...root.querySelectorAll("*")];
  for (const element of elements) {
    if (element instanceof HTMLInputElement || element instanceof HTMLTextAreaElement || element instanceof HTMLSelectElement) {
      if (element instanceof HTMLInputElement && /^(hidden|checkbox|radio|range|color|file|image)$/.test(element.type)) continue;
      if (hidden(element)) continue;
      const value = element instanceof HTMLSelectElement ? element.selectedOptions[0]?.text ?? "" : element.value;
      if (value.trim()) check(element, value.trim(), getComputedStyle(element).color);
      else if (element.getAttribute("placeholder")) check(element, "placeholder: " + element.getAttribute("placeholder"), getComputedStyle(element, "::placeholder").color);
      continue;
    }
    const text = [...element.childNodes].filter((n) => n.nodeType === Node.TEXT_NODE).map((n) => n.textContent).join(" ").replace(/\s+/g, " ").trim();
    // Separators and lone punctuation carry nothing to read
    if (!/[\p{L}\p{N}]/u.test(text) || hidden(element)) continue;
    const style = getComputedStyle(element);
    check(element, text, element instanceof SVGElement ? style.fill : style.color);
  }
  return results;
}

async function run(page: Page, name: string, state: string, root = "body"): Promise<Finding[]> {
  return (await page.evaluate(audit, root)).map((f) => ({ page: name, state, ...f }));
}

/** Opens `url` and audits it as it loads */
export async function auditPage(page: Page, url: string, name = url) {
  await page.goto(url, { waitUntil: "load" });
  await page.waitForLoadState("networkidle", { timeout: 10_000 }).catch(() => {});
  await page.addStyleTag({ content: "*, *::before, *::after { transition: none !important; animation: none !important; }" });
  await page.mouse.move(0, 0);
  return run(page, name, "");
}

/** What the page only shows after a click: collapsed parts, every tab, modal, menu, popover and date picker */
export async function auditStates(page: Page, name: string) {
  const findings: Finding[] = [];
  const jquery = await page.evaluate(() => !!(window as any).jQuery);
  if (!jquery) return findings;

  await page.evaluate(() => {
    const $ = (window as any).jQuery;
    $(".collapsed-card").removeClass("collapsed-card").children(".card-body, .card-footer").show();
    $(".nav-sidebar .has-treeview").addClass("menu-open").children(".nav-treeview").show();
    $(".collapse:not(.navbar-collapse)").addClass("show");
    document.querySelectorAll("details").forEach((d) => (d.open = true));
  });
  findings.push(...(await run(page, name, "expanded")));
  // jQuery animations (CSS ones are already off) would be measured half faded in
  await page.evaluate(() => ((window as any).jQuery.fx.off = true));

  const tabs = await page.locator('[data-toggle="tab"], [data-toggle="pill"]').count();
  for (let i = 0; i < tabs; i++) {
    const tab = await page.evaluate((i) => {
      const link = document.querySelectorAll('[data-toggle="tab"], [data-toggle="pill"]')[i] as HTMLElement | undefined;
      if (!link) return null;
      (window as any).jQuery(link).tab("show");
      return link.getAttribute("href") ?? link.getAttribute("data-target") ?? String(i);
    }, i);
    if (tab === null) continue;
    await page.waitForLoadState("networkidle", { timeout: 5_000 }).catch(() => {});
    await page.waitForTimeout(250); // widgets that fade themselves in when first shown
    findings.push(...(await run(page, name, `tab ${tab}`)));
  }

  const modals = await page.locator(".modal").count();
  for (let i = 0; i < modals; i++) {
    const id = await page.evaluate((i) => {
      const modal = document.querySelectorAll(".modal")[i] as HTMLElement | undefined;
      if (!modal || modal.classList.contains("bootbox")) return null;
      modal.setAttribute("data-audit", "modal");
      (window as any).jQuery(modal).modal("show");
      return modal.id || String(i);
    }, i);
    if (id === null) continue;
    await page.waitForTimeout(150);
    findings.push(...(await run(page, name, `modal ${id}`, '[data-audit="modal"]')));
    await page.evaluate(() => {
      const $ = (window as any).jQuery;
      $('[data-audit="modal"]').modal("hide").removeAttr("data-audit").hide();
      $(".modal-backdrop").remove();
      $("body").removeClass("modal-open");
    });
  }

  await page.evaluate(() => (window as any).jQuery(".dropdown-menu").addClass("show"));
  findings.push(...(await run(page, name, "menus")));
  await page.evaluate(() => (window as any).jQuery(".dropdown-menu").removeClass("show"));

  await page.evaluate(() => {
    const $ = (window as any).jQuery;
    $('[data-toggle="popover"]').popover("show");
    $('[data-toggle="tooltip"]').tooltip("show");
  });
  await page.waitForTimeout(100);
  findings.push(...(await run(page, name, "popovers")));
  await page.evaluate(() => {
    const $ = (window as any).jQuery;
    $('[data-toggle="popover"]').popover("hide");
    $('[data-toggle="tooltip"]').tooltip("hide");
    $(".popover, .tooltip").remove();
  });

  const pickers = await page.evaluate(() => {
    const $ = (window as any).jQuery;
    let shown = 0;
    $("input").each(function (this: HTMLElement) {
      const picker = $(this).data("daterangepicker");
      if (picker && !shown) { picker.show(); shown++; }
    });
    return shown;
  });
  if (pickers) findings.push(...(await run(page, name, "date picker", ".daterangepicker")));
  return findings;
}

/** Audits a dialog the caller has just opened (bootbox, SweetAlert, a picker), then reloads nothing */
export async function auditOpen(page: Page, name: string, state: string, root: string) {
  await page.waitForTimeout(300);
  return run(page, name, state, root);
}

/** One line per different problem (same colours on the same kind of element), with where it was first seen */
export function summarise(findings: Finding[]) {
  const seen = new Map<string, { finding: Finding; count: number; pages: Set<string> }>();
  for (const finding of findings) {
    const key = `${finding.colour} on ${finding.background} ${finding.selector.split(" > ").slice(-2).join(" > ")}`;
    const entry = seen.get(key) ?? { finding, count: 0, pages: new Set<string>() };
    entry.count++;
    entry.pages.add(finding.page);
    seen.set(key, entry);
  }
  return [...seen.values()]
    .sort((a, b) => a.finding.ratio - b.finding.ratio)
    .map(({ finding: f, count, pages }) =>
      `${f.ratio}:1 (needs ${f.needed}) ${f.colour} on ${f.background}  ${f.selector}  "${f.text}"  [${f.page}${f.state ? " " + f.state : ""}; ${count}x on ${pages.size} pages]`);
}
