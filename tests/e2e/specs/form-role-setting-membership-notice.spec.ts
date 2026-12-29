import { expect, test, type Page } from "@playwright/test";
import { ensureMembershipEnabled, firstFormId } from "../support/urm";
import { loginAsAdmin } from "../support/wp";

const ROLE_SELECT = "#user_registration_form_setting_default_user_role";
const ROLE_NOTICE = ".ur-role-membership-notice";
const NON_DEFAULT_ROLE = "editor";
const FORM_SAVE_ACTION = "user_registration_form_save_action";

/** The slice of jQuery the builder events need. */
type BuilderJQuery = {
	(target: string | Document): {
		first(): { append(html: string): void };
		remove(): void;
		trigger(event: string, args?: unknown[]): void;
	};
};

/** Open the builder for a form and switch to its settings tab. */
async function openBuilder(page: Page, formId: number) {
	await page.goto(
		`/wp-admin/admin.php?page=add-new-registration&edit-registration=${formId}`
	);
	await page
		.locator('.ur-tab-lists a[href="#ur-tab-field-settings"]')
		.click();
	await page.locator(ROLE_SELECT).waitFor({ state: "visible" });
}

/** Click Save and wait for the builder's own form-save request to finish. */
async function saveForm(page: Page) {
	const saved = page.waitForResponse(
		(r) =>
			r.url().includes("admin-ajax.php") &&
			(r.request().postData() ?? "").includes(FORM_SAVE_ACTION)
	);
	await page.locator(".ur_save_form_action_button").first().click();
	await saved;
}

/** Fire the events the builder raises when a field is added to or removed from the form. */
async function raiseFieldEvent(
	page: Page,
	event: "ur_new_field_created" | "ur_field_removed",
	fieldKey?: string
) {
	await page.evaluate(
		({ event, fieldKey }) => {
			const $ = (window as unknown as { jQuery: BuilderJQuery }).jQuery;
			if (event === "ur_new_field_created") {
				$(".ur-selected-inputs")
					.first()
					.append(
						'<div data-field-key="membership" class="ur-field ur-qa-membership"></div>'
					);
				$(document).trigger(event);
			} else {
				$(".ur-qa-membership").remove();
				$(document).trigger(event, [{ fieldKey }]);
			}
		},
		{ event, fieldKey }
	);
}

/**
 * @area    membership
 * @tier    fresh
 * @guards  themegrill/user-registration-pro#1898
 * @why     The form's "User Role After Registration" stays editable because a paid
 *          membership leaves the user on the form role until payment is confirmed.
 *          A notice explains that the membership role takes over once active; it
 *          shows while the form has a Membership field and hides again when the
 *          field is removed, and the saved role is never touched.
 */
test.describe("form role setting with a Membership field @fresh", () => {
	test.beforeEach(async ({ page }) => {
		await loginAsAdmin(page);
		await ensureMembershipEnabled(page);
	});

	test("notice follows the Membership field and the dropdown stays editable @fresh @membership", async ({
		page
	}) => {
		await openBuilder(page, await firstFormId(page));

		await expect(page.locator(ROLE_SELECT)).toBeEnabled();
		await expect(page.locator(ROLE_NOTICE)).toBeHidden();

		await raiseFieldEvent(page, "ur_new_field_created");
		await expect(page.locator(ROLE_NOTICE)).toBeVisible();
		await expect(page.locator(ROLE_SELECT)).toBeEnabled();

		await raiseFieldEvent(page, "ur_field_removed", "membership");
		await expect(page.locator(ROLE_NOTICE)).toBeHidden();
		await expect(page.locator(ROLE_SELECT)).toBeEnabled();
	});

	test("notice hides when the row holding the Membership field is deleted @fresh @membership", async ({
		page
	}) => {
		await openBuilder(page, await firstFormId(page));
		await page
			.locator('.ur-tab-lists a[href="#ur-tab-registered-fields"]')
			.click();
		await page.locator(".ur-add-new-row").first().click();

		const row = page
			.locator(".ur-input-grids .ur-single-row:visible")
			.last();
		await row
			.locator(".ur-grid-list-item")
			.first()
			.evaluate((cell) => {
				cell.insertAdjacentHTML(
					"beforeend",
					'<div class="ur-selected-item"><div class="ur-field" data-field-key="membership"></div></div>'
				);
			});
		// The same event a real field drop raises.
		await page.evaluate(() => {
			const $ = (window as unknown as { jQuery: BuilderJQuery }).jQuery;
			$(document).trigger("ur_new_field_created");
		});
		await expect(page.locator(ROLE_NOTICE)).not.toHaveCSS(
			"display",
			"none"
		);

		await row.hover();
		await row.locator(".ur-remove-row").click();
		await page.locator(".swal2-confirm").click();
		await expect(page.locator(ROLE_NOTICE)).toHaveCSS("display", "none");
	});

	test("a non-default role survives save and reload @fresh @membership", async ({
		page
	}) => {
		const formId = await firstFormId(page);
		await openBuilder(page, formId);

		const original = await page.locator(ROLE_SELECT).inputValue();
		await page.locator(ROLE_SELECT).selectOption(NON_DEFAULT_ROLE);
		await saveForm(page);

		try {
			await openBuilder(page, formId);
			await expect(page.locator(ROLE_SELECT)).toHaveValue(
				NON_DEFAULT_ROLE
			);
		} finally {
			await page.locator(ROLE_SELECT).selectOption(original);
			await saveForm(page);
		}
	});
});
