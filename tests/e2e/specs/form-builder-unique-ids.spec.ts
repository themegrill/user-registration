import { expect, test } from "@playwright/test";
import { gotoAdminPage, loginAsAdmin } from "../support/wp";

/**
 * Regression for themegrill/user-registration-pro#1667 — the Form Builder
 * rendered the same id on several elements (settings tabs vs settings panels,
 * field lists), which is invalid HTML.
 */
test.describe("form builder unique ids @fresh", () => {
	test("no id repeats on the Add New form screen @fresh @admin", async ({
		page
	}) => {
		await loginAsAdmin(page);
		await gotoAdminPage(page, "add-new-registration");
		await page
			.locator("#ur-field-all-settings")
			.waitFor({ state: "attached" });

		const duplicates = await page.evaluate(() => {
			const counts: Record<string, number> = {};
			document.querySelectorAll("[id]").forEach((el) => {
				counts[el.id] = (counts[el.id] || 0) + 1;
			});
			return Object.keys(counts).filter((id) => counts[id] > 1);
		});

		expect(duplicates).toEqual([]);
	});
});

test.describe("form builder settings tabs @fresh", () => {
	test("integrations tab still lists integrations and back returns to General @fresh @admin", async ({
		page
	}) => {
		await loginAsAdmin(page);
		await gotoAdminPage(page, "add-new-registration");
		await page
			.locator(
				'.ur-tab-lists li[aria-controls="ur-tab-field-settings"] a'
			)
			.click();

		await page.locator("#ur-settings-nav-integration-settings").click();
		await expect(
			page
				.locator("#ur-tab-field-settings .integration-lists-settings")
				.first()
		).toBeVisible();
		await expect(
			page.locator("#integration-selection-settings")
		).toBeVisible();

		await page.locator("#integration_settings_back").click();
		await expect(
			page.locator(
				"#general-settings.form-settings-tab, #ur-settings-nav-general-settings"
			)
		).toHaveClass(/active/);
		await expect(
			page.locator("form#ur-field-settings #general-settings")
		).toBeVisible();
	});
});
