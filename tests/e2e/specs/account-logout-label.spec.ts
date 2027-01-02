import { expect, test } from "@playwright/test";
import path from "node:path";

// Loads the real account script and the bundled SweetAlert, without a live site.
test("Logout popup shows the link label as typed @fresh", async ({ page }) => {
	const root = path.resolve(__dirname, "../../..");
	const label = "Sign out <this device>";
	const errors: string[] = [];
	page.on("pageerror", (error) => errors.push(error.message));
	await page.setContent(
		'<a class="urcma-users-logout" href="#menu-done">Leave</a><a class="ur-logout" href="#content-done"></a>'
	);
	for (const file of [
		"node_modules/jquery/dist/jquery.js",
		"assets/js/sweetalert2/sweetalert2.js",
		"assets/js/tooltipster/tooltipster.bundle.js"
	]) {
		await page.addScriptTag({ path: path.join(root, file) });
	}
	await page.addScriptTag({
		content:
			'window.user_registration_params = { logout_popup_text: "Log out now?", logout_popup_cancel_text: "Cancel" };'
	});
	await page.addScriptTag({
		path: path.join(root, "assets/js/frontend/my-account.js")
	});

	const contentLink = page.locator("a.ur-logout");
	await contentLink.evaluate((link, text) => {
		link.textContent = text;
	}, label);
	await contentLink.click();
	await expect(page.locator(".swal2-title")).toHaveText(label + "?");
	await expect(page.locator(".swal2-confirm")).toHaveText(label);
	await page.locator(".swal2-cancel").click();
	await expect(page.locator(".swal2-popup")).toHaveCount(0);
	expect(page.url()).not.toContain("content-done");

	await page.locator(".urcma-users-logout").click();
	await expect(page.locator(".swal2-title")).toHaveText("Leave?");
	await page.locator(".swal2-confirm").click();
	await expect(page).toHaveURL(/#menu-done$/);
	expect(errors).toEqual([]);
});
