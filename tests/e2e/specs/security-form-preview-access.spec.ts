import { expect, test } from "@playwright/test";
import { BASE_URL, STRONG_PASSWORD, uniqueEmail, uniqueUsername } from "../support/env";
import { ensureFirstRun, firstFormId } from "../support/urm";
import { loginAsAdmin, newVisitor, restNonce } from "../support/wp";

/**
 * @area    registration
 * @tier    fresh
 * @guards  themegrill/user-registration-pro#2149
 * @why     The form preview printed the title of any post id for any logged-in
 *          user. On a WooCommerce site that title is the coupon code.
 */
test("form and email previews are limited to registration managers @fresh @admin @registration", async ({
  page,
  browser,
}) => {
  await loginAsAdmin(page);
  await ensureFirstRun(page);
  const formId = await firstFormId(page);
  const nonce = await restNonce(page);
  const secret = `Preview secret ${uniqueUsername("title")}`;
  const username = uniqueUsername("preview");
  const email = uniqueEmail("preview");

  const created = await page.evaluate(
    async ({ nonce, secret, username, email, password }) => {
      const headers = { "Content-Type": "application/json", "X-WP-Nonce": nonce };
      const post = await fetch("/wp-json/wp/v2/posts", {
        method: "POST",
        headers,
        credentials: "same-origin",
        body: JSON.stringify({ title: secret, status: "private", content: "hidden" }),
      }).then((response) => response.json());
      const user = await fetch("/wp-json/wp/v2/users", {
        method: "POST",
        headers,
        credentials: "same-origin",
        body: JSON.stringify({ username, email, password, roles: ["subscriber"] }),
      }).then((response) => response.json());
      const me = await fetch("/wp-json/wp/v2/users/me", {
        headers,
        credentials: "same-origin",
      }).then((response) => response.json());
      return {
        postId: Number(post.id) || 0,
        userId: Number(user.id) || 0,
        adminId: Number(me.id) || 0,
      };
    },
    { nonce, secret, username, email, password: STRONG_PASSWORD },
  );

  let visitor;
  let subscriberContext;

  try {
    expect(created.postId, "private post was created").toBeGreaterThan(0);
    expect(created.userId, "subscriber was created").toBeGreaterThan(0);

    await page.goto("/wp-admin/admin.php?page=user-registration");
    await expect(page.locator("body")).not.toContainText("Fatal error");
    const formPreviewLink = page.locator(`a[href*="ur_preview"][href*="form_id=${formId}"]`);
    await expect(formPreviewLink.first()).toHaveAttribute("href", /_wpnonce=/);
    const formPreview = await formPreviewLink.first().getAttribute("href");

    await page.goto("/wp-admin/admin.php?page=user-registration-settings&tab=email&section=ur_settings_admin_email");
    await expect(page.locator("body")).not.toContainText("Fatal error");
    const emailPreviewLink = page.locator("a.user-registration-email-preview").first();
    await expect(emailPreviewLink).toHaveAttribute("href", /_wpnonce=/);
    const emailPreview = await emailPreviewLink.getAttribute("href");

    const bare = `/?ur_preview=1&form_id=${created.postId}`;
    const adminBare = await page.goto(bare);
    expect(adminBare?.status()).toBe(403);
    expect(await page.content()).not.toContain(secret);

    // Email previews stay nonce-gated even with Customizer-looking query args.
    const emailBareCustomize = await page.goto(
      "/?ur_email_preview=admin_email&customize_messenger_channel=preview-0",
    );
    expect(emailBareCustomize?.status()).toBe(403);

    const swapped = new URL(formPreview!, page.url());
    swapped.searchParams.set("form_id", String(created.postId));
    const wrongType = await page.goto(swapped.toString());
    expect(wrongType?.status()).toBe(403);
    expect(await page.content()).not.toContain(secret);

    const allowed = await page.goto(formPreview!);
    expect(allowed?.status()).toBe(200);
    await expect(page.locator(".ur-form-preview-title")).toBeVisible();

    const emailAllowed = await page.goto(emailPreview!);
    expect(emailAllowed?.status()).toBe(200);
    expect(await page.content()).not.toContain("Sorry, you are not allowed to preview this.");

    visitor = await newVisitor(browser);
    const visitorPage = await visitor.newPage();
    const visitorDenied = await visitorPage.goto(bare);
    expect(visitorDenied?.status()).toBe(403);
    expect(await visitorPage.content()).not.toContain(secret);
    const emailDenied = await visitorPage.goto("/?ur_email_preview=admin_email");
    expect(emailDenied?.status()).toBe(403);

    subscriberContext = await browser.newContext({
      baseURL: BASE_URL,
      ignoreHTTPSErrors: true,
    });
    const subscriberPage = await subscriberContext.newPage();
    await subscriberPage.goto("/wp-login.php");
    await subscriberPage.fill("#user_login", username);
    await subscriberPage.fill("#user_pass", STRONG_PASSWORD);
    await subscriberPage.click("#wp-submit");
    await subscriberPage.waitForLoadState("domcontentloaded");
    await subscriberPage.goto("/");
    await expect(subscriberPage.locator("body")).toHaveClass(/logged-in/);
    const subscriberDenied = await subscriberPage.goto(bare);
    expect(subscriberDenied?.status()).toBe(403);
    expect(await subscriberPage.content()).not.toContain(secret);
    const subscriberForm = await subscriberPage.goto(`/?ur_preview=1&form_id=${formId}`);
    expect(subscriberForm?.status()).toBe(403);
    const subscriberEmail = await subscriberPage.goto("/?ur_email_preview=admin_email");
    expect(subscriberEmail?.status()).toBe(403);
    // Admin nonces must not authorize a subscriber.
    const subscriberStolenForm = await subscriberPage.goto(formPreview!);
    expect(subscriberStolenForm?.status()).toBe(403);
    const subscriberStolenEmail = await subscriberPage.goto(emailPreview!);
    expect(subscriberStolenEmail?.status()).toBe(403);
  } finally {
    await visitor?.close();
    await subscriberContext?.close();
    await page.goto("/wp-admin/");
    await page.evaluate(
      async ({ nonce, postId, userId, adminId }) => {
        const headers = { "X-WP-Nonce": nonce, "Content-Type": "application/json" };
        await fetch(`/wp-json/wp/v2/posts/${postId}?force=true`, {
          method: "DELETE",
          headers,
          credentials: "same-origin",
        });
        await fetch(`/wp-json/wp/v2/users/${userId}?force=true&reassign=${adminId}`, {
          method: "DELETE",
          headers,
          credentials: "same-origin",
        });
      },
      { nonce, postId: created.postId, userId: created.userId, adminId: created.adminId },
    );
  }
});
