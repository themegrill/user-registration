import { test, expect, type Page } from "@playwright/test";
import fs from "node:fs";
import path from "node:path";

const root = path.resolve(__dirname, "../../..");
const ORIGIN = "https://ur-security.test";
const HOSTILE_ARROW = "<img src=x onerror=window.__pwn=1>";

/** The real date picker init block, cut from the shipped script so the test can never drift from it. */
function datePickerInitSource(): string {
	const source = fs.readFileSync(
		path.join(root, "assets/js/frontend/user-registration.js"),
		"utf8"
	);
	const start = source.indexOf(
		'if ($("input.ur-flatpickr-field").length) {'
	);
	const end = source.indexOf("// Handel WYSIWYG", start);
	expect(
		start,
		"date picker init found in user-registration.js"
	).toBeGreaterThan(-1);
	expect(
		end,
		"date picker init end found in user-registration.js"
	).toBeGreaterThan(start);
	const block = source.slice(start, end).replace(/\}\);\s*$/, "");
	return `(function ($) { ${block} })(jQuery);`;
}

/** A blank page on a real origin, with jQuery and the bundled flatpickr loaded. */
async function datePickerPage(page: Page) {
	await page.route(`${ORIGIN}/**`, (route) =>
		route.fulfill({
			contentType: "text/html",
			body: "<!doctype html><html><body></body></html>"
		})
	);
	await page.goto(`${ORIGIN}/`);
	await page.addScriptTag({
		path: path.join(root, "node_modules/jquery/dist/jquery.min.js")
	});
	await page.addScriptTag({
		path: path.join(root, "assets/js/flatpickr/flatpickr.min.js")
	});
}

// These specs run the real front-end script in an isolated page; they do not touch a live site.
test("The date picker ignores elements outside the plugin's forms and never reads arrows from data attributes (isolated browser) @fresh @security", async ({
	page
}) => {
	await datePickerPage(page);

	const result = await page.evaluate(
		async ({ init, hostile }) => {
			document.body.innerHTML =
				`<span id="outside" class="ur-flatpickr-field" data-prev-arrow="${hostile.replace(/"/g, "&quot;")}" data-next-arrow="${hostile.replace(/"/g, "&quot;")}"></span>` +
				'<div class="ur-frontend-form"><span id="wrapped" class="ur-flatpickr-field" data-id="wrapped"' +
				` data-prev-arrow="${hostile.replace(/"/g, "&quot;")}" data-next-arrow="${hostile.replace(/"/g, "&quot;")}"></span><input id="dob" type="text" data-id="dob" class="ur-flatpickr-field"` +
				` data-prev-arrow="${hostile.replace(/"/g, "&quot;")}" data-next-arrow="${hostile.replace(/"/g, "&quot;")}"></div>` +
				// The WooCommerce add-on prints synced date fields in a plain .user-registration wrapper.
				'<div class="user-registration"><input id="wc" type="text" data-id="wc" class="ur-flatpickr-field"></div>';
			// eslint-disable-next-line no-eval
			(0, eval)(init);
			(document.getElementById("wc") as HTMLElement).click();
			(document.getElementById("outside") as HTMLElement).click();
			(document.getElementById("wrapped") as HTMLElement).click();
			(document.getElementById("dob") as HTMLElement).click();
			// An injected image reports its error on a later task, so give it one before reading the flag.
			await new Promise((r) => setTimeout(r, 300));
			const w = window as unknown as { __pwn?: number };
			return {
				pwn: w.__pwn ?? 0,
				images: document.querySelectorAll("img").length,
				outsideInitialised: !!(
					document.getElementById("outside") as unknown as {
						_flatpickr?: unknown;
					}
				)._flatpickr,
				insideInitialised: !!(
					document.getElementById("dob") as unknown as {
						_flatpickr?: unknown;
					}
				)._flatpickr,
				// Post content can add the wrapper class but cannot add an input, so a wrapped span must stay inert.
				wrappedInitialised: !!(
					document.getElementById("wrapped") as unknown as {
						_flatpickr?: unknown;
					}
				)._flatpickr,
				wcInitialised: !!(
					document.getElementById("wc") as unknown as {
						_flatpickr?: unknown;
					}
				)._flatpickr,
				arrowSvgs: document.querySelectorAll(
					".flatpickr-prev-month svg, .flatpickr-next-month svg"
				).length
			};
		},
		{ init: datePickerInitSource(), hostile: HOSTILE_ARROW }
	);

	expect(result.pwn).toBe(0);
	expect(result.images).toBe(0);
	expect(result.outsideInitialised).toBe(false);
	expect(result.insideInitialised).toBe(true);
	expect(result.wrappedInitialised).toBe(false);
	expect(result.wcInitialised).toBe(true);
	expect(result.arrowSvgs).toBe(4);
});

test("The profile screen date picker never reads arrows from data attributes (isolated browser) @fresh @security", async ({
	page
}) => {
	await datePickerPage(page);
	await page.addScriptTag({
		path: path.join(root, "assets/js/admin/ur-profile-datepicker.js")
	});

	const result = await page.evaluate(async (hostile) => {
		document.body.innerHTML = `<input id="d" type="text" class="ur-flatpickr-field" data-id="d" data-prev-arrow="${hostile.replace(/"/g, "&quot;")}" data-next-arrow="${hostile.replace(/"/g, "&quot;")}">`;
		(document.getElementById("d") as HTMLElement).click();
		// An injected image reports its error on a later task, so give it one before reading the flag.
		await new Promise((r) => setTimeout(r, 300));
		return {
			pwn: (window as unknown as { __pwn?: number }).__pwn ?? 0,
			images: document.querySelectorAll("img").length,
			arrowSvgs: document.querySelectorAll(
				".flatpickr-prev-month svg, .flatpickr-next-month svg"
			).length
		};
	}, HOSTILE_ARROW);

	expect(result.pwn).toBe(0);
	expect(result.images).toBe(0);
	expect(result.arrowSvgs).toBe(2);
});
