import { expect, test, type Page } from "@playwright/test";
import { ensureFirstRun, firstFormId } from "../support/urm";
import { gotoAdminPage, loginAsAdmin, restNonce } from "../support/wp";

/**
 * Regression for themegrill/user-registration-pro#1667 — the Form Builder
 * rendered the same id on several elements (settings tabs vs settings panels,
 * field lists, empty field previews), which is invalid HTML.
 */
const MULTIPLE_REGISTRATION_SLUG = "user-registration-multiple-registration";

/** Ids that appear on more than one element of the current page. */
async function duplicateIds(page: Page): Promise<string[]> {
	return await page.evaluate(() => {
		const counts: Record<string, number> = {};
		document.querySelectorAll("[id]").forEach((el) => {
			counts[el.id] = (counts[el.id] || 0) + 1;
		});
		return Object.keys(counts).filter((id) => counts[id] > 1);
	});
}

/** Open the builder for the site's first saved form. */
async function openSavedForm(page: Page): Promise<void> {
	await loginAsAdmin(page);
	await ensureFirstRun(page);
	const formId = await firstFormId(page);
	await gotoAdminPage(
		page,
		"add-new-registration",
		`&edit-registration=${formId}`
	);
	await page.locator("#ur-field-all-settings").waitFor({ state: "attached" });
}

/** Open the builder for a brand new form, which needs Multiple Registration on. */
async function openNewForm(page: Page): Promise<void> {
	await loginAsAdmin(page);
	await ensureFirstRun(page);
	const nonce = await restNonce(page);
	await page.evaluate(
		async ({ nonce, slug }) => {
			await fetch("/wp-json/user-registration/v1/modules/activate", {
				method: "POST",
				headers: {
					"Content-Type": "application/json",
					"X-WP-Nonce": nonce
				},
				credentials: "same-origin",
				body: JSON.stringify({
					slug,
					name: "Multiple Registration",
					type: "feature"
				})
			});
		},
		{ nonce, slug: MULTIPLE_REGISTRATION_SLUG }
	);
	await gotoAdminPage(page, "add-new-registration");
	await expect(page).not.toHaveURL(/edit-registration=/);
	await page.locator("#ur-field-all-settings").waitFor({ state: "attached" });
}

test.describe("form builder unique ids @fresh", () => {
	test("no id repeats on a saved form @fresh @admin", async ({ page }) => {
		await openSavedForm(page);

		expect(await duplicateIds(page)).toEqual([]);
	});

	test("no id repeats on a new form, and empty field names print no id @fresh @admin", async ({
		page
	}) => {
		await openNewForm(page);

		expect(await duplicateIds(page)).toEqual([]);
		await expect(page.locator('[id="ur-input-type-"]')).toHaveCount(0);
	});
});

test.describe("form builder settings tabs @fresh", () => {
	test.beforeEach(async ({ page }) => {
		await openSavedForm(page);
		await page
			.locator(
				'.ur-tab-lists li[aria-controls="ur-tab-field-settings"] a'
			)
			.click();
	});

	test("integrations tab still lists integrations and back returns to General @fresh @admin", async ({
		page
	}) => {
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
			page.locator("#ur-settings-nav-general-settings")
		).toHaveClass(/active/);
		await expect(
			page.locator("form#ur-field-settings #general-settings")
		).toBeVisible();
	});

	test("a locked integration still opens the upgrade modal @fresh @admin", async ({
		page
	}) => {
		await page.locator("#ur-settings-nav-integration-settings").click();
		await page
			.locator(
				"#ur-tab-field-settings .integration-lists-settings.ur-nav-premium"
			)
			.first()
			.click();

		await expect(
			page.locator(".user-registration-swal2-modal")
		).toBeVisible();
	});
});
