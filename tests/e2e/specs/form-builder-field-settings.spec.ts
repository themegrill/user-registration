import { expect, test } from "@playwright/test";
import { ensureFirstRun, firstFormId } from "../support/urm";
import { loginAsAdmin } from "../support/wp";

/**
 * Regression coverage for one of the five console defects fixed under
 * themegrill/user-registration-pro#1684.
 *
 * The issue also reported the `username_length` advanced-setting field on the
 * Username field rendering an unparseable default value. That fix is real
 * (`includes/form/settings/class-ur-setting-user_login.php`) but is not
 * covered here: `UR_Form_Handler::create()`'s blank-form template already
 * bakes an explicit `"username_length":""` into every new form's saved JSON,
 * so a freshly-created form never exercises the PHP `default` fallback the
 * fix touches — only a pre-existing form saved before that key existed does,
 * and there is no fixture-safe way to manufacture that state without writing
 * directly to a form's `post_content` in the product's internal field-JSON
 * format, which is more coupling to an implementation detail than this spec
 * should take on.
 */
test.describe("form builder @fresh", () => {
  test.beforeEach(async ({ page }) => {
    await loginAsAdmin(page);
    await ensureFirstRun(page);
  });

  /**
   * @area    registration
   * @tier    fresh
   * @guards  themegrill/user-registration-pro#1684
   * @source  verify-fix 2026-10-01
   * @why     `ur-form-preview-template.php` called `wp_head()` before the
   *          `<!DOCTYPE html>` declaration. `wp_head()` echoes real output
   *          (title tag, meta tags, RSS links) immediately, so those bytes
   *          reached the browser ahead of the doctype — enough to force the
   *          page into Quirks Mode, which breaks standard CSS box-sizing on
   *          the preview relative to the live form. Verified failing
   *          (`document.compatMode === "BackCompat"`) against the pre-fix
   *          template before confirming it passes against the fix.
   */
  test("form preview page is not forced into Quirks Mode @fresh @registration", async ({ page }) => {
    const formId = await firstFormId(page);
    await page.goto("/wp-admin/admin.php?page=user-registration");
    const preview = page.locator(`a[href*="ur_preview"][href*="form_id=${formId}"]`).first();
    await expect(preview).toHaveAttribute("href", /_wpnonce=/);
    const href = await preview.getAttribute("href");
    expect(href).toBeTruthy();
    await page.goto(href!);

    const compatMode = await page.evaluate(() => document.compatMode);
    expect(compatMode, "the form preview page rendered in Quirks Mode").toBe("CSS1Compat");
  });

  /**
   * @area    registration
   * @tier    fresh
   * @guards  themegrill/user-registration-pro#1666
   * @why     The builder inputs had no programmatic label, so assistive
   *          technology had only the placeholder to go on.
   */
  test("builder search box and field options are tied to their labels @fresh @registration", async ({ page }) => {
    const formId = await firstFormId(page);
    await page.goto(`/wp-admin/admin.php?page=add-new-registration&edit-registration=${formId}`);
    await expect(page.locator("#ur-search-fields")).toHaveAccessibleName("Search Fields");

    const fields = page.locator(".ur-selected-item");
    for (const index of [0, 1]) {
      await fields.nth(index).click({ position: { x: 10, y: 10 } });
      await expect(fields.nth(index)).toHaveClass(/ur-item-active/);

      for (const setting of ["label", "description", "placeholder"]) {
        const input = page.locator(`#ur-setting-form [data-field="${setting}"]`);
        const id = await input.getAttribute("id");
        expect(id, `the ${setting} input has no id`).toBeTruthy();
        await expect(page.locator(`[id="${id}"]`)).toHaveCount(1);
        await expect(page.locator(`#ur-setting-form label[for="${id}"]`)).toHaveCount(1);
      }
    }
  });
});
