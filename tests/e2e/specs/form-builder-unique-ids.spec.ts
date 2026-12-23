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
