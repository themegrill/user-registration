import { expect, test } from "@playwright/test";
import path from "node:path";

if (process.env.UR_SECURITY_CHROMIUM_BINARY) {
	test.use({
		launchOptions: {
			executablePath: process.env.UR_SECURITY_CHROMIUM_BINARY
		}
	});
}

// Exercise the real account script and bundled SweetAlert, without a live site.
test("Logout labels remain text and unrelated post links are ignored @fresh @security", async ({
	page
}) => {
	const root = path.resolve(__dirname, "../../..");
	const errors: string[] = [];
	page.on("pageerror", (error) => errors.push(error.message));
	await page.setContent(
		'<div id="user-registration"><a id="earlier-link" class="ur-logout" href="#earlier">Earlier link</a></div><a id="post-link" class="ur-logout" href="#post">Post link</a><div id="user-registration"><nav class="user-registration-MyAccount-navigation"><a id="custom-logout" class="urcma-users-logout" href="#custom-logged-out">Custom logout</a></nav><div class="user-registration-MyAccount-content"><a id="logout" class="ur-logout" href="#logged-out">Sign out</a></div></div>'
	);
	await page.addScriptTag({
		path: path.join(root, "node_modules/jquery/dist/jquery.js")
	});
	await page.addScriptTag({
		path: path.join(root, "assets/js/sweetalert2/sweetalert2.js")
	});
	await page.addScriptTag({
		path: path.join(root, "assets/js/tooltipster/tooltipster.bundle.js")
	});
	await page.addScriptTag({
		content:
			'window.user_registration_params = { logout_popup_text: "Are you sure you want to logout?", logout_popup_cancel_text: "Cancel" };'
	});
	await page.addScriptTag({
		path: path.join(root, "assets/js/frontend/my-account.js")
	});

	await page.locator("#earlier-link").click();
	await expect(page.locator(".swal2-popup")).toHaveCount(0);

	await page.locator("#post-link").click();
	await expect(page.locator(".swal2-popup")).toHaveCount(0);

	const hostile = '<img src=x onerror="window.logoutXss=true">';
	await page.locator("#logout").evaluate((link, text) => {
		link.textContent = text;
	}, hostile);
	await page.locator("#logout").click();
	await expect(page.locator(".swal2-title")).toHaveText(hostile + "?");
	await expect(page.locator(".swal2-confirm")).toHaveText(hostile);
	await expect(
		page.locator(".swal2-title img, .swal2-confirm img")
	).toHaveCount(0);
	expect(
		await page.evaluate(() => (window as any).logoutXss)
	).toBeUndefined();
	await page.locator(".swal2-cancel").click();
	await expect(page.locator(".swal2-popup")).toHaveCount(0);
	expect(page.url()).not.toContain("logged-out");

	await page.locator("#custom-logout").click();
	await expect(page.locator(".swal2-title")).toHaveText("Custom logout?");
	await expect(page.locator(".swal2-confirm")).toHaveText("Custom logout");
	await page.locator(".swal2-confirm").click();
	await expect(page).toHaveURL(/#custom-logged-out$/);
	expect(errors).toEqual([]);
});
