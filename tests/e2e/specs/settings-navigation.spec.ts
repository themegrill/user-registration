import { expect, test } from "@playwright/test";
import { gotoAdminPage, loginAsAdmin } from "../support/wp";

/** Retired tab names that old bookmarks and released add-ons still link to. */
const MOVED_TABS = [
  ["captcha", "registration_login", "captcha"],
  ["ur_membership&section=payment_settings", "payment", "payment-method"],
  ["social_connect", "registration_login", "social-connect"],
  ["user-registration-mailchimp", "integration", "email-marketing"],
];

test.describe("settings navigation @fresh", () => {
  test.beforeEach(async ({ page }) => {
    await loginAsAdmin(page);
  });

  test("a retired tab link opens the screen that replaced it @fresh @admin", async ({
    page,
  }) => {
    for (const [from, tab, section] of MOVED_TABS) {
      await gotoAdminPage(page, `user-registration-settings&tab=${from}`);
      await expect(page).toHaveURL(
        new RegExp(`&tab=${tab}&section=${section}$`),
      );
    }
  });

  test("an unknown tab says so instead of opening General @fresh @admin", async ({
    page,
  }) => {
    await gotoAdminPage(page, "user-registration-settings&tab=no-such-tab");
    await expect(
      page.getByRole("heading", { name: "Settings page not found" }),
    ).toBeVisible();
    await expect(page).toHaveURL(/&tab=no-such-tab$/);
  });
});
