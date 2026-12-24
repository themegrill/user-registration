import { expect, test, type Page } from "@playwright/test";
import fs from "node:fs";
import path from "node:path";
import { runSecurityRegression } from "../support/security";

const root = path.resolve(__dirname, "../../..");
const fixture: { cases: StepCase[]; grids: [string, string][] } = JSON.parse(
	fs.readFileSync(
		path.join(root, "tests/security/number-field-step-cases.json"),
		"utf8"
	)
);

type StepCase = { min: string; step: string; value: string; valid: boolean };

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Number field decimal step no longer crashes and counts steps from the minimum (isolated PHP) @fresh @registration", async () => {
	await runSecurityRegression("number-field-step-validation", 41);
});

const validators = [
	{
		script: "assets/js/frontend/user-registration-form-validator.js",
		params: "user_registration_params",
		form: '<div class="ur-frontend-form"><div class="user-registration"><form class="register">FIELD</form></div></div>'
	},
	{
		script: "assets/js/admin/user-registration-backend-form-validator.js",
		params: "urUsersl10n",
		form: '<div id="user-registration-pro-single-user-view"><div class="ur-frontend-form"><form>FIELD</form></div></div>'
	}
];

/** Boot the shipped validator script over one Number field, with the real jQuery Validation library. */
async function loadValidator(
	page: Page,
	{ script, params, form }: (typeof validators)[number]
) {
	// The wrappers matter: the scripts place the error message two levels above the input.
	const field =
		'<div class="form-row"><span><input type="number" name="qty" class="input-text"></span></div>';
	await page.setContent(form.replace("FIELD", field));
	await page.addScriptTag({
		path: require.resolve("jquery/dist/jquery.min.js")
	});
	await page.addScriptTag({
		path: path.join(root, "assets/js/frontend/jquery.validate.js")
	});
	await page.addScriptTag({
		content: `window.${params} = {
      message_confirm_number_field_step: "Please enter a multiple of %qty%.",
      message_confirm_number_field_step_from: "Please enter a multiple of %qty%, counting from %min%."
    };`
	});
	await page.addScriptTag({ path: path.join(root, script) });
	await page.evaluate(() => (window as any).jQuery(window).trigger("load"));
}

// The browser must give the same verdict as the server for the same field, or the form cannot be submitted.
for (const validator of validators) {
	test(`Number field step check in the browser matches the server: ${validator.script} (isolated browser) @fresh @registration`, async ({
		page
	}) => {
		await loadValidator(page, validator);

		const result = await page.evaluate(
			({ cases, grids }) => {
				const $ = (window as any).jQuery;
				const input = document.querySelector(
					"input"
				) as HTMLInputElement;
				const validatorInstance = $("form").validate();
				const check = (min: string, step: string, value: string) => {
					if (min === "") input.removeAttribute("min");
					else input.setAttribute("min", min);
					input.setAttribute("step", step);
					input.value = value;
					return validatorInstance.element(input) as boolean;
				};
				const places = (n: string) => (n.split(".")[1] || "").length;

				const wrongCases = cases
					.filter((c) => check(c.min, c.step, c.value) !== c.valid)
					.map(
						(c) =>
							`min '${c.min}' step '${c.step}' value ${c.value}`
					);

				const wrongGrid: string[] = [];
				for (const [min, step] of grids) {
					const decimals = Math.max(places(min), places(step));
					const scale = 10 ** decimals;
					for (let i = 0; i < 1000; i++) {
						const units =
							Math.round(Number(min) * scale) +
							i * Math.round(Number(step) * scale);
						const on = (units / scale).toFixed(decimals);
						const off = ((units * 10 + 1) / (scale * 10)).toFixed(
							decimals + 1
						);
						if (!check(min, step, on))
							wrongGrid.push(
								`min ${min} step ${step} refused ${on}`
							);
						if (check(min, step, off))
							wrongGrid.push(
								`min ${min} step ${step} accepted ${off}`
							);
					}
				}

				const message = (min: string, step: string, value: string) => {
					check(min, step, value);
					return $("label.user-registration-error").text();
				};

				// The Range field's slider only yields values counted from its Minimum.
				input.type = "range";
				input.setAttribute("max", "9");
				const rangeSlider = check("1", "2", "7");
				input.type = "number";
				input.removeAttribute("max");

				return {
					rangeSlider,
					wrongCases,
					wrongGrid: wrongGrid.slice(0, 5),
					emptyOptional: check("-3", "2", ""),
					fromMinimum: message("1", "2", "4"),
					plain: message("", "2", "3")
				};
			},
			{ cases: fixture.cases, grids: fixture.grids }
		);

		expect(result.wrongCases).toEqual([]);
		expect(result.wrongGrid).toEqual([]);
		expect(result.emptyOptional).toBe(true);
		expect(result.rangeSlider).toBe(true);
		expect(result.fromMinimum).toBe(
			"Please enter a multiple of 2, counting from 1."
		);
		expect(result.plain).toBe("Please enter a multiple of 2.");
	});
}
