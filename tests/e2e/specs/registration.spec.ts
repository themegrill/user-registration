import { expect, test } from "@playwright/test";
import { ensureFirstRun, firstFormId, registerOn, registrationPageFor } from "../support/urm";
import { deleteUserByEmail, ensurePage, loginAsAdmin, newVisitor } from "../support/wp";

/**
 * Ported from UR-Automation `02__form_settings` — "Validate User Approval and
 * Login Options (Auto Approval and Manual Login)" (tag ci_cd) — and the
 * registration half of `04__setting_general_options`.
 *
 * The Robot original rebuilt a form through the builder UI first. That is not
 * what the test is about: its assertions are all about what happens on submit.
 * Building the form is setup, so this uses the site's existing form and spends
 * its assertions on the outcome instead.
 */
test.describe("registration @fresh", () => {
  test("a visitor can register and the account is created @fresh @registration", async ({ page, browser }) => {
    await loginAsAdmin(page);
    await ensureFirstRun(page);
    const formId = await firstFormId(page);
    const url = await registrationPageFor(page, formId);

    // A real visitor is not logged in; reuse of the admin session here would
    // hide any capability bug in the front-end submit path.
    const visitor = await newVisitor(browser);
    const guest = await visitor.newPage();
    const account = await registerOn(guest, url);

    // A successful registration either prints a notice in place or, when a
    // membership plan is involved, redirects to the thank-you page. Accept
    // both: which one happens is form configuration, not correctness.
    const notice = guest.locator(".ur-message, .user-registration-message, .ur-error").first();
    await expect(notice).toBeVisible();
    const message = await notice.innerText();
    expect(message, `registration returned: ${message}`).toMatch(
      /success|registered|verify|approval|confirm|thank you/i,
    );
    expect(message, "registration reported an error").not.toMatch(/is required|invalid|already/i);

    // The notice is not the evidence — the user row is. This product's history
    // is full of success messages printed over a write that did not happen.
    await page.goto(`/wp-admin/users.php?s=${encodeURIComponent(account.email)}`);
    await expect(page.locator("#the-list")).toContainText(account.username);

    await deleteUserByEmail(page, account.email);
    await visitor.close();
  });

  /**
   * @area    registration
   * @tier    fresh
   * @guards  #1725
   * @source  verify-fix 2026-10-05
   * @why     The required-field asterisk was #ff4f55, 3.23:1 on white, below the
   *          4.5:1 minimum for body text (WCAG 1.4.3) and the only required cue
   *          on the form. Computes the ratio from the rendered colour against the
   *          first opaque ancestor background (white if none). Deliberately does
   *          not pin the exact hex.
   */
  test("required-field asterisks meet the 4.5:1 text contrast minimum @fresh @registration", async ({ page, browser }) => {
    await loginAsAdmin(page);
    await ensureFirstRun(page);
    const url = await registrationPageFor(page, await firstFormId(page));

    const visitor = await newVisitor(browser);
    const guest = await visitor.newPage();
    await guest.goto(url);

    const marker = guest.locator(".ur-frontend-form .required").first();
    await expect(marker).toBeVisible();
    const ratio = await marker.evaluate((el) => {
      const rgb = (css: string) => css.match(/[\d.]+/g)!.map(Number);
      const lin = (c: number) => ((c /= 255) <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4);
      const luminance = ([r, g, b]: number[]) => 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b);
      let node: Element | null = el;
      let background = [255, 255, 255];
      while (node) {
        const [r, g, b, a = 1] = rgb(getComputedStyle(node).backgroundColor);
        if (a === 1) {
          background = [r, g, b];
          break;
        }
        node = node.parentElement;
      }
      const [lighter, darker] = [luminance(rgb(getComputedStyle(el).color)), luminance(background)].sort((x, y) => y - x);
      return (lighter + 0.05) / (darker + 0.05);
    });
    expect(ratio, "asterisk contrast against its background").toBeGreaterThanOrEqual(4.5);
    await visitor.close();
  });

  /**
   * @area    registration
   * @tier    fresh
   * @guards  user-registration-pro#2111
   * @source  write-spec 2026-11-30
   * @why     Input masks were applied to every .ur-masked-input on the page and
   *          imported every data-inputmask* option, so markup in page content could
   *          switch on colorMask and inject its mask string as HTML. Asserts that no
   *          colormask wrapper or injected node appears, that a plain mask in a form
   *          still applies, and that a hostile input inside a form is not coloured.
   *          Deliberately does not pin which elements the plugin masks beyond that.
   */
  test("page content cannot switch on color masks or inject markup through input masks @fresh @registration", async ({ page, browser }) => {
    await loginAsAdmin(page);
    await ensureFirstRun(page);
    const formId = await firstFormId(page);
    const hostile = (flag: string) => `&lt;img src=x onerror=window.${flag}=1&gt;`;
    const url = await ensurePage(page, {
      slug: "qa-input-mask-markup",
      title: "QA Input Mask Markup",
      content: [
        `<!-- wp:shortcode -->[user_registration_form id="${formId}"]<!-- /wp:shortcode -->`,
        "<!-- wp:html -->",
        `<textarea id="qa-mask-outside" class="ur-masked-input" data-inputmask="'mask': '${hostile("__qaMaskOutside")}'" data-inputmask-colormask="true">x</textarea>`,
        `<div class="ur-frontend-form"><form onsubmit="return false">`,
        `<input type="text" id="qa-mask-plain" class="ur-masked-input" data-inputmask="'mask':'(999) 999-9999'">`,
        `<input type="text" id="qa-mask-hostile" class="ur-masked-input" data-inputmask="'mask': '${hostile("__qaMaskInside")}'" data-inputmask-colormask="true">`,
        `</form></div>`,
        "<!-- /wp:html -->",
      ].join("\n"),
    });

    const visitor = await newVisitor(browser);
    const guest = await visitor.newPage();
    await guest.goto(url);
    await expect(guest.locator("#qa-mask-plain")).toBeVisible();
    // The injected image's onerror fires asynchronously, so give it time to run.
    await guest.waitForTimeout(1000);

    const state = await guest.evaluate(() => {
      const masked = (id: string) => Boolean((document.getElementById(id) as any)?.inputmask);
      return {
        colorMasks: document.querySelectorAll(".im-colormask").length,
        injectedImages: document.querySelectorAll('img[src="x"]').length,
        executed: ["__qaMaskOutside", "__qaMaskInside"].filter((flag) => (window as any)[flag]),
        outsideMasked: masked("qa-mask-outside"),
        plainMasked: masked("qa-mask-plain"),
      };
    });
    expect(state.executed, "mask strings from page content ran script").toEqual([]);
    expect(state.colorMasks, "color mask wrappers created from page content").toBe(0);
    expect(state.injectedImages, "mask string written into the page as markup").toBe(0);
    expect(state.outsideMasked, "a field outside the plugin's forms was masked").toBe(false);
    expect(state.plainMasked, "a plain mask inside a form stopped applying").toBe(true);
    await visitor.close();
  });
});
