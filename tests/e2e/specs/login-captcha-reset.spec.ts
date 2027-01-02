import { expect, test, type Page } from "@playwright/test";
import path from "node:path";

/**
 * A failed Ajax login has already spent the CAPTCHA token, so the widget must be
 * reset for the retry. Runs the real frontend script against stubbed providers,
 * so it needs no site and no provider keys.
 */
const root = path.resolve(__dirname, "..", "..", "..");

type TestWindow = {
	calls: string[];
	jQuery: (target: unknown) => {
		trigger: (name: string, args: unknown[]) => void;
	};
};

const cases = [
	{
		name: "Turnstile",
		global: "ur_cloudflare_recaptcha_code",
		code: { site_key: "key", version: "cloudflare" },
		node: '<div id="node_recaptcha_login" class="cf-turnstile"></div>',
		onload: "onloadURTurnstileCallback",
		expected: ["reset:widget-1"]
	},
	{
		name: "hCaptcha",
		global: "ur_hcaptcha_recaptcha_code",
		code: { site_key: "key", version: "hCaptcha" },
		node: '<div id="node_recaptcha_login" class="g-recaptcha-hcaptcha"></div>',
		onload: "onloadURHcaptchaCallback",
		expected: ["reset:widget-1"]
	},
	{
		name: "reCAPTCHA v2",
		global: "ur_recaptcha_code",
		code: { site_key: "key", version: "v2", is_invisible: false },
		node: '<div id="node_recaptcha_login" class="g-recaptcha"></div>',
		onload: "onloadURRecaptchaCallback",
		expected: ["reset:widget-1"]
	},
	{
		name: "reCAPTCHA v2 invisible",
		global: "ur_recaptcha_code",
		code: { site_key: "key", version: "v2", is_invisible: true },
		node: '<div id="node_recaptcha_login" class="g-recaptcha" data-size="invisible"></div>',
		onload: "onloadURRecaptchaCallback",
		expected: ["reset:widget-1", "execute:widget-1"]
	},
	{
		name: "reCAPTCHA v3",
		global: "ur_v3_recaptcha_code",
		code: { site_key: "key", version: "v3" },
		node: '<div id="node_recaptcha_login" class="g-recaptcha-v3"><textarea id="g-recaptcha-response"></textarea></div>',
		onload: null,
		expected: ["execute:key"]
	}
];

async function loadLoginForm(
	page: Page,
	node: string,
	captcha: (typeof cases)[number]
) {
	// The script's own loaders request the provider SDKs; answer with nothing.
	await page.route("**/*", (route) =>
		route.fulfill({ contentType: "text/javascript", body: "" })
	);
	await page.setContent(
		`<div class="ur-frontend-form"><form class="login">
      <div id="ur-recaptcha-node">${node}</div>
      <button type="button" class="ur-submit-button">Login<span></span></button>
    </form></div>`
	);
	await page.addScriptTag({
		path: path.join(root, "node_modules/jquery/dist/jquery.min.js")
	});
	await page.addScriptTag({
		content: `
      var user_registration_params = { ursL10n: {} };
      var ${captcha.global} = ${JSON.stringify(captcha.code)};
      window.calls = [];
      var provider = {
        render: function (node, options) { window.options = options; window.calls.push("render"); return "widget-1"; },
        reset: function (id) { window.calls.push("reset:" + id); },
        execute: function (id) { window.calls.push("execute:" + id); return Promise.resolve("token"); },
        ready: function (callback) { callback(); },
      };
      window.turnstile = window.hcaptcha = window.grecaptcha = provider;
    `
	});
	await page.addScriptTag({
		path: path.join(
			root,
			"assets/js/frontend/user-registration-recaptcha.js"
		)
	});
}

// The Pro login popup renames the widget node on page load.
const variants = [
	{ where: "", id: "node_recaptcha_login" },
	{ where: " in a popup", id: "node_recaptcha_login_popup_1" }
];

for (const captcha of cases) {
	for (const { where, id } of variants) {
		test(`Failed Ajax login resets ${captcha.name}${where} @fresh`, async ({
			page
		}) => {
			const node = captcha.node.replace("node_recaptcha_login", id);
			await loadLoginForm(page, node, captcha);

			if (captcha.onload) {
				await page.evaluate(
					(name) =>
						(window as unknown as Record<string, () => void>)[
							name
						](),
					captcha.onload
				);
				// The dedicated loaders render a few seconds after the page asks them to.
				await page.waitForFunction(
					() =>
						(window as unknown as TestWindow).calls.includes(
							"render"
						),
					null,
					{ timeout: 20_000 }
				);
			}

			await page.evaluate(() => {
				const w = window as unknown as TestWindow;
				w.calls = [];
				w.jQuery(document).trigger(
					"user_registration_after_login_failed",
					[w.jQuery(".ur-submit-button")]
				);
			});

			await expect
				.poll(async () => {
					const calls = await page.evaluate(
						() => (window as unknown as TestWindow).calls
					);
					// The loaders can render a second time after the reset.
					return calls.filter((call) => call !== "render");
				})
				.toEqual(captcha.expected);
		});
	}
}

// The Two Factor add-on prints this while it has the account locked out.
const lockout = '<span id="user_registration_tfa_remaining_time"></span>';

for (const { name, message, locked } of [
	{ name: "unlocks the button", message: "<span></span>", locked: false },
	{ name: "keeps a Two Factor lockout", message: lockout, locked: true }
]) {
	test(`A new Turnstile token ${name} @fresh`, async ({ page }) => {
		const turnstile = cases[0];
		await loadLoginForm(page, turnstile.node, turnstile);
		await page.evaluate(() =>
			(
				window as unknown as Record<string, () => void>
			).onloadURTurnstileCallback()
		);
		await page.waitForFunction(() => "options" in window, null, {
			timeout: 20_000
		});

		// The login script prints the error after the failed event.
		await page.evaluate((html) => {
			const w = window as unknown as TestWindow;
			w.jQuery(document).trigger("user_registration_after_login_failed", [
				w.jQuery(".ur-submit-button")
			]);
			document
				.querySelector(".ur-frontend-form")!
				.insertAdjacentHTML("afterbegin", html);
		}, message);
		const button = page.locator(".ur-submit-button");
		await expect(button).toBeDisabled();

		await page.evaluate(() =>
			(
				window as unknown as { options: { callback: () => void } }
			).options.callback()
		);
		await expect(button).toBeEnabled({ enabled: !locked });
	});
}

for (const [state, grecaptcha] of [
	["blocked", null],
	["not ready", {}]
] as const) {
	test(`A ${state} v3 script does not break the failed login @fresh`, async ({
		page
	}) => {
		const v3 = cases[cases.length - 1];
		await loadLoginForm(page, v3.node, v3);

		// trigger() throws, and this rejects, if the reset handler throws.
		await page.evaluate((stub) => {
			const w = window as unknown as TestWindow & {
				grecaptcha?: unknown;
			};
			w.grecaptcha = stub;
			w.jQuery(document).trigger("user_registration_after_login_failed", [
				w.jQuery(".ur-submit-button")
			]);
		}, grecaptcha);
	});
}
