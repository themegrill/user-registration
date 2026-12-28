import { expect, test } from "@playwright/test";
import { ensureMembershipEnabled } from "../support/urm";
import { gotoAdminPage, loginAsAdmin } from "../support/wp";

/**
 * themegrill/user-registration-pro#1640 — Settings > General > Pages must not
 * offer the Membership Pricing Page selector while no membership plan exists;
 * it shows a "create a membership" notice instead, and the selector returns
 * as soon as a plan exists.
 */
const PRICING_SELECT = "#user_registration_membership_pricing_page_id";
const NOTICE_TEXT = "No membership plans yet";

async function openPagesSettings(page: import("@playwright/test").Page) {
  await gotoAdminPage(page, "user-registration-settings", "&tab=general&section=pages");
}

async function planRowCount(page: import("@playwright/test").Page) {
  await page.goto("/wp-admin/edit.php?post_type=ur_membership");
  return page.locator("#the-list tr:not(.no-items)").count();
}

async function deletePlan(page: import("@playwright/test").Page, name: string) {
  await gotoAdminPage(page, "user-registration-membership");
  const row = page.locator("tr", { hasText: name });
  if (!(await row.count())) return;
  const action = row.first().locator("a[aria-label='Delete this item'], a:has-text('Trash')");
  if (!(await action.count())) return;
  await action.first().evaluate((el) => (el as HTMLElement).click());
  const confirm = page.locator(".swal2-confirm");
  await confirm.waitFor({ state: "visible", timeout: 15_000 });
  await confirm.click();
  await gotoAdminPage(page, "user-registration-membership");
  await expect(page.locator("#wpbody-content")).not.toContainText(name);
}

test.describe("membership pricing page setting @fresh", () => {
  test("the pricing page selector is replaced by a notice until a plan exists @fresh @membership", async ({ page }) => {
    await loginAsAdmin(page);
    await ensureMembershipEnabled(page);

    // The empty state can only be asserted on an instance with no plans at all.
    test.skip((await planRowCount(page)) > 0, "instance already has membership plans");

    // A saved pricing page keeps the selector visible so it can be changed or cleared; start without one.
    await openPagesSettings(page);
    if (await page.locator(PRICING_SELECT).count()) {
      await page.locator(PRICING_SELECT).selectOption({ index: 0 });
      await page.locator("input[name=save]").click();
      await page.waitForLoadState("domcontentloaded");
      await openPagesSettings(page);
    }
    await expect(page.locator("#wpbody-content")).toContainText(NOTICE_TEXT);
    await expect(page.locator(PRICING_SELECT)).toHaveCount(0);
    await expect(page.getByRole("link", { name: /Create a membership/ })).toHaveAttribute(
      "href",
      /page=user-registration-membership&action=add_new_membership/,
    );

    const name = `QA Notice ${Date.now().toString(36)}`;
    await gotoAdminPage(page, "user-registration-membership", "&action=add_new_membership");
    await page.locator("#ur-input-type-membership-name").fill(name);
    await page.locator("#ur-membership-free-type").check();
    // Inactive so no registration form picks the plan up and it stays deletable.
    const status = page.locator("#ur-membership-status");
    if (await status.isChecked()) await status.uncheck();
    await page.getByRole("button", { name: "Publish" }).click();
    await page.waitForURL(/page=user-registration-membership(?!.*action=add_new)/, { timeout: 30_000 });

    try {
      await openPagesSettings(page);
      await expect(page.locator(PRICING_SELECT)).toHaveCount(1);
      await expect(page.locator("#wpbody-content")).not.toContainText(NOTICE_TEXT);
    } finally {
      await deletePlan(page, name);
    }
  });
});
