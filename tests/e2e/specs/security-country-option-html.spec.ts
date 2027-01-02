import { test, expect, type Page } from "@playwright/test";
import fs from "node:fs";
import path from "node:path";

const root = path.resolve(__dirname, "../../..");
const ORIGIN = "https://ur-security.test";
const HOSTILE_HTML = "<img src=x onerror=window.__pwn=1>";

/** The real country-option handler, cut from the shipped script so the test can never drift from it. */
function countryOptionInitSource(): string {
	const source = fs.readFileSync(
		path.join(root, "assets/js/frontend/user-registration.js"),
		"utf8"
	);
	const start = source.indexOf(
		"Append a country option and Remove it on click"
	);
	const end = source.indexOf(
		'$(document).on("urm_show_action_message"',
		start
	);
	expect(
		start,
		"country option handler found in user-registration.js"
	).toBeGreaterThan(-1);
	expect(
		end,
		"country option handler end found in user-registration.js"
	).toBeGreaterThan(start);
	const commentStart = source.lastIndexOf("/**", start);
	const block = source.slice(commentStart, end);
	return `(function ($) { ${block} })(jQuery);`;
}

async function blankPage(page: Page) {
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
}

function hostileHolder(value: string, html: string): string {
	return (
		'<span hidden class="ur-data-holder" data-option-value="' +
		value.replace(/"/g, "&quot;") +
		'" data-option-html="' +
		html.replace(/"/g, "&quot;") +
		'"></span>'
	);
}

// These specs run the real front-end script in an isolated page; they do not touch a live site.
test("The country option handler ignores forged post markup and never writes option labels as HTML (isolated browser) @fresh @security", async ({
	page
}) => {
	await blankPage(page);

	const result = await page.evaluate(
		async ({ init, hostile, holder }) => {
			document.body.innerHTML =
				// Contributor post markup: Group-block classes, not a plugin form.
				'<div class="user-registration-EditProfileForm edit-profile">' +
				'<div class="field-country">' +
				holder +
				'<select id="forged"><option value="">Select</option></select>' +
				"</div></div>" +
				// Forged wrapper classes too, but no real <form>: still not the plugin form.
				'<div class="ur-frontend-form"><div class="user-registration-EditProfileForm edit-profile">' +
				'<div class="field-country">' +
				holder +
				'<select id="forged-wrapped"><option value="">Select</option></select>' +
				"</div></div></div>" +
				// Real plugin form: labels must still be treated as text.
				'<div class="ur-frontend-form ur-edit-profile">' +
				'<form class="user-registration-EditProfileForm edit-profile" data-form-id="12">' +
				'<div class="field-country">' +
				hostile.pluginHolder +
				'<select id="plugin"><option value="US">United States (US)</option></select>' +
				"</div>" +
				'<div class="field-country">' +
				hostile.safeHolder +
				'<select id="safe"><option value="US">United States (US)</option></select>' +
				"</div>" +
				// Existing option whose value holds selector characters: must be detected, not duplicated.
				'<div class="field-country">' +
				hostile.quotedHolder +
				'<select id="quoted"><option value="Q\'&quot;]x">Q</option></select>' +
				"</div></form></div>";
			// eslint-disable-next-line no-eval
			(0, eval)(init);
			await new Promise((r) => setTimeout(r, 300));
			const quotedCount =
				document.querySelectorAll("#quoted option").length;
			const pluginOption = document.querySelector(
				"#plugin option.ur-remove"
			) as HTMLOptionElement | null;
			const safeOption = document.querySelector(
				"#safe option.ur-remove"
			) as HTMLOptionElement | null;
			(document.querySelector("#safe") as HTMLElement).click();
			const removedOnClick = !document.querySelector(
				"#safe option.ur-remove"
			);
			return {
				pwn: (window as unknown as { __pwn?: number }).__pwn ?? 0,
				images: document.querySelectorAll("img").length,
				forgedAppended: !!document.querySelector(
					"#forged option.ur-remove"
				),
				forgedWrappedAppended: !!document.querySelector(
					"#forged-wrapped option.ur-remove"
				),
				pluginText: pluginOption ? pluginOption.textContent : "",
				pluginValue: pluginOption ? pluginOption.value : "",
				pluginHtml: pluginOption ? pluginOption.innerHTML : "",
				safeText: safeOption ? safeOption.textContent : "",
				safeValue: safeOption ? safeOption.value : "",
				quotedCount,
				removedOnClick
			};
		},
		{
			init: countryOptionInitSource(),
			hostile: {
				pluginHolder: hostileHolder(
					"XX'>" + HOSTILE_HTML,
					HOSTILE_HTML
				),
				safeHolder: hostileHolder("NP", "Nepal"),
				quotedHolder: hostileHolder("Q'\"]x", "Q")
			},
			holder: hostileHolder("XX", HOSTILE_HTML)
		}
	);

	expect(result.pwn).toBe(0);
	expect(result.images).toBe(0);
	expect(result.forgedAppended).toBe(false);
	expect(result.forgedWrappedAppended).toBe(false);
	expect(result.pluginText).toBe(HOSTILE_HTML);
	expect(result.pluginHtml).not.toContain("<img");
	expect(result.pluginValue).toBe("XX'>" + HOSTILE_HTML);
	expect(result.safeText).toBe("Nepal");
	expect(result.safeValue).toBe("NP");
	expect(result.quotedCount).toBe(1);
	expect(result.removedOnClick).toBe(true);
});
