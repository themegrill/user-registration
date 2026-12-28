import { test, expect, type Page } from "@playwright/test";
import fs from "node:fs";
import path from "node:path";

const root = path.resolve(__dirname, "../../..");
const ORIGIN = "https://ur-security.test";

/** The real sanitizer source, cut from the shipped script so the test can never drift from it. */
function sanitizerSource(): string {
  const source = fs.readFileSync(path.join(root, "assets/js/frontend/ur-tooltip-sanitize.js"), "utf8");
  const start = source.indexOf("var UR_TOOLTIP_ALLOWED_HTML");
  const endMarker = "return doc.body.innerHTML;\n}";
  const end = source.indexOf(endMarker, start);
  expect(start, "sanitizer found in ur-tooltip-sanitize.js").toBeGreaterThan(-1);
  expect(end, "sanitizer end found in ur-tooltip-sanitize.js").toBeGreaterThan(start);
  return source.slice(start, end + endMarker.length);
}

/** A blank page on a real origin, so relative links resolve the way they do on a site. */
async function blankPage(page: Page) {
  await page.route(`${ORIGIN}/**`, (route) =>
    route.fulfill({ contentType: "text/html", body: "<!doctype html><html><body></body></html>" }),
  );
  await page.goto(`${ORIGIN}/`);
}

// These specs run the real front-end scripts in an isolated page; they do not touch a live site.
test("Tooltip content keeps safe markup and drops anything that runs (isolated browser) @fresh @security", async ({ page }) => {
  await blankPage(page);
  await page.addScriptTag({ content: sanitizerSource() });

  const clean = await page.evaluate(() => {
    const run = (html: string) => (window as unknown as { ur_sanitize_tooltip_html: (h: string) => string }).ur_sanitize_tooltip_html(html);
    return {
      img: run("<img src=x onerror=window.__pwn=1>"),
      script: run("<script>window.__pwn=2</script>ok"),
      jsHref: run('<a href="javascript:window.__pwn=3">x</a>'),
      dataImg: run('<img src="data:image/svg+xml;base64,AAAA" alt="a">'),
      handlers: run('<strong onmouseover="window.__pwn=4" style="x:y" id="a" data-x="1">hi</strong>'),
      iframe: run('<iframe srcdoc="<script>1</script>"></iframe>t'),
      svg: run("<svg onload=window.__pwn=5></svg>"),
      relKept: run('<a href="https://example.com" target="_blank" rel="nofollow">x</a>'),
      relAdded: run('<a href="https://example.com" target="_blank">x</a>'),
      relative: run('<a href="/membership/">x</a>'),
      logo: run('<img src="https://example.com/logo.png" alt="Logo" width="40" onclick="x()">'),
      table: run('<table><tbody><tr><th colspan="2">Bank</th></tr><tr><td>IBAN</td><td>123</td></tr></tbody></table>'),
      heading: run("<h4>Account</h4><hr>"),
      bank: run('Pay<br><button class="view-bank-data" onclick="x()">View</button><div class="upgrade-info urm-d-none"><b>Bank</b></div>'),
      text: run("a < b & c"),
    };
  });

  // Nothing active survives.
  expect(clean.img).toBe('<img src="x">');
  expect(clean.script).toBe("ok");
  expect(clean.jsHref).toBe("<a>x</a>");
  expect(clean.dataImg).toBe('<img alt="a">');
  expect(clean.handlers).toBe("<strong>hi</strong>");
  expect(clean.iframe).toBe("t");
  expect(clean.svg).toBe("");
  expect(await page.evaluate(() => Object.keys(window).filter((k) => k.startsWith("__pwn")))).toEqual([]);

  // Links keep their author's rel and gain the tokens a new tab needs.
  expect(clean.relKept).toContain('rel="nofollow noopener noreferrer"');
  expect(clean.relAdded).toContain('rel="noopener noreferrer"');
  expect(clean.relative).toBe('<a href="/membership/">x</a>');

  // Legitimate bank details and formatting are kept.
  expect(clean.logo).toBe('<img src="https://example.com/logo.png" alt="Logo" width="40">');
  expect(clean.table).toContain("<table>");
  expect(clean.table).toContain('<th colspan="2">Bank</th>');
  expect(clean.heading).toBe("<h4>Account</h4><hr>");
  expect(clean.bank).toBe('Pay<br><button class="view-bank-data">View</button><div class="upgrade-info urm-d-none"><b>Bank</b></div>');
  expect(clean.text).toBe("a &lt; b &amp; c");
});

test("The colour mask never writes mask text into the page as HTML (isolated browser) @fresh @security", async ({ page }) => {
  await blankPage(page);
  await page.addScriptTag({ path: path.join(root, "node_modules/jquery/dist/jquery.min.js") });
  await page.addScriptTag({ path: path.join(root, "assets/js/inputmask/jquery.inputmask.bundle.js") });

  const result = await page.evaluate(async () => {
    const w = window as unknown as { jQuery: unknown; Inputmask: (o: Record<string, unknown>) => { mask: (el: HTMLElement) => void }; __pwn?: number };
    document.body.innerHTML = '<input id="evil" type="text"><input id="phone" type="text">';
    const type = async (id: string, value: string) => {
      const input = document.getElementById(id) as HTMLInputElement;
      input.focus();
      input.value = value;
      input.dispatchEvent(new Event("input", { bubbles: true }));
      await new Promise((r) => setTimeout(r, 400));
    };
    // Backslashes make every character of the markup a literal, which is what a hostile data-inputmask supplies.
    const hostile = Array.from("<img src=x onerror=window.__pwn=1>").map((c) => "\\" + c).join("") + "9";
    w.Inputmask({ mask: hostile, colorMask: true, placeholder: "_" }).mask(document.getElementById("evil") as HTMLElement);
    await type("evil", "5");
    const evil = { images: document.querySelectorAll(".im-colormask img").length, text: document.querySelector(".im-colormask .im-static")?.textContent ?? "" };

    w.Inputmask({ mask: "(999) 999-9999", colorMask: true }).mask(document.getElementById("phone") as HTMLElement);
    await type("phone", "5551234567");
    return { evil, pwn: w.__pwn ?? 0, phone: (document.getElementById("phone") as HTMLInputElement).value };
  });

  expect(result.pwn).toBe(0);
  expect(result.evil.images).toBe(0);
  expect(result.evil.text).toContain("<img");
  expect(result.phone).toBe("(555) 123-4567");
});

/** The real ur_init_tooltips, cut from a shipped script. */
function initTooltipsSource(script: string): string {
  const source = fs.readFileSync(path.join(root, script), "utf8");
  const start = source.indexOf("function ur_init_tooltips");
  const end = source.indexOf("\n}\n", start);
  expect(start, `ur_init_tooltips found in ${script}`).toBeGreaterThan(-1);
  return source.slice(start, end + 3);
}

for (const script of ["assets/js/frontend/my-account.js", "assets/js/admin/admin.js"]) {
test(`A data-tooltip-content attribute is never parsed as HTML by the tooltip library: ${script} (isolated browser) @fresh @security`, async ({ page }) => {
  await blankPage(page);
  await page.addScriptTag({ path: path.join(root, "node_modules/jquery/dist/jquery.min.js") });
  await page.addScriptTag({ path: path.join(root, "assets/js/tooltipster/tooltipster.bundle.js") });
  await page.addScriptTag({ content: sanitizerSource() });
  await page.addScriptTag({ content: initTooltipsSource(script) });

  const pwn = await page.evaluate(async () => {
    const w = window as unknown as { jQuery: (s: string) => unknown; ur_init_tooltips: (e: unknown) => void; __pwn?: number };
    document.body.innerHTML =
      '<span class="user-registration-help-tip" data-tooltip-content="&lt;img src=x onerror=window.__pwn=1&gt;">a</span>';
    w.ur_init_tooltips(w.jQuery(".user-registration-help-tip"));
    await new Promise((r) => setTimeout(r, 500));
    return w.__pwn ?? 0;
  });

  expect(pwn).toBe(0);
});
}
