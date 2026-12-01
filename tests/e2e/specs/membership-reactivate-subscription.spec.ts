import { expect, test } from "@playwright/test";
import { execFile } from "node:child_process";
import fs from "node:fs/promises";
import path from "node:path";
import { promisify } from "node:util";

const run = promisify(execFile);
const root = path.resolve(__dirname, "../../..");

test.describe("subscription reactivation regression @fresh @membership", () => {
  test("gateway refusal and Stripe API errors do not reactivate cancelled subscriptions (isolated PHP) @fresh @membership", async () => {
    const script = path.join(root, "tests/e2e/support/reactivate-subscription-regression.php");
    const result = await run(process.env.UR_SECURITY_PHP_BINARY ?? "php", [script], {
      cwd: root,
      timeout: 30_000,
    });
    expect(result.stderr, "PHP warnings/errors must fail the regression").toBe("");
    expect(result.stdout.trim()).toBe("21 assertions passed");
  });

  test("Reactivate button shows error toast on JSON refusal, string error, and HTTP 500 responses @fresh @membership", async ({
    page,
  }) => {
    const jqueryPath = path.join(root, "node_modules/jquery/dist/jquery.min.js");
    const frontendJsPath = path.join(
      root,
      "assets/js/modules/membership/frontend/user-registration-membership-frontend.js",
    );
    const [jqueryCode, frontendJsCode] = await Promise.all([
      fs.readFile(jqueryPath, "utf8"),
      fs.readFile(frontendJsPath, "utf8"),
    ]);

    let ajaxMode: "refusal" | "stringError" | "http500" = "refusal";

    await page.route("https://reactivate-test.local/**", async (route) => {
      const url = route.request().url();
      if (url.endsWith("/wp-admin/admin-ajax.php")) {
        if (ajaxMode === "refusal") {
          await route.fulfill({
            status: 200,
            contentType: "application/json",
            body: JSON.stringify({
              success: false,
              data: {
                message:
                  "This subscription has been permanently cancelled and cannot be reactivated. Please purchase the plan again to re-subscribe.",
              },
            }),
          });
          return;
        }

        if (ajaxMode === "stringError") {
          await route.fulfill({
            status: 200,
            contentType: "application/json",
            body: JSON.stringify({
              success: false,
              data: "Wrong request.",
            }),
          });
          return;
        }

        await route.fulfill({
          status: 500,
          contentType: "text/html",
          body: "There has been a critical error on this website.",
        });
        return;
      }

      await route.fulfill({
        status: 200,
        contentType: "text/html",
        body: `<!doctype html>
<html>
  <body>
    <div class="user-registration-page">
      <div class="notice-container"></div>
      <a class="reactivate-membership-button" href="#" data-id="296">Reactivate</a>
    </div>
  </body>
</html>`,
      });
    });

    await page.goto("https://reactivate-test.local/my-account/");
    await page.addScriptTag({ content: jqueryCode });
    await page.addScriptTag({
      content: `
        window.ur_membership_frontend_localized_data = {
          ajax_url: "https://reactivate-test.local/wp-admin/admin-ajax.php",
          _nonce: "test-nonce",
          supported_currencies: {},
          labels: {
            i18n_dismiss: "Dismiss",
            i18n_reactivate_error: "Could not reactivate your membership. Please try again or contact support.",
            network_error: "Network error"
          }
        };
        jQuery(document).on("urm_show_action_message", function (e, data) {
          jQuery(".user-registration-membership-notice__message").text(data.message);
          jQuery(".user-registration-membership-notice__container").show();
        });
      `,
    });
    await page.addScriptTag({ content: frontendJsCode });

    // Case 1: JSON error response renders even when .notice-container already exists.
    ajaxMode = "refusal";
    await page.locator(".reactivate-membership-button").click();
    const message = page.locator(".user-registration-membership-notice__message");
    await expect(message).toContainText("permanently cancelled");
    await expect(page.locator(".reactivate-membership-button")).not.toBeDisabled();

    // Dismiss button closes the toast.
    await page.locator(".user-registration-membership__close_notice").click();
    await expect(page.locator(".user-registration-membership-notice__container")).toBeHidden();

    // Case 2: Plain-string wp_send_json_error() payload displays the server message.
    ajaxMode = "stringError";
    await page.locator(".reactivate-membership-button").click();
    await expect(message).toHaveText("Wrong request.");
    await expect(page.locator(".reactivate-membership-button")).not.toBeDisabled();

    // Case 3: Non-2xx HTTP 500 response shows generic fallback message instead of failing silently.
    ajaxMode = "http500";
    await page.locator(".reactivate-membership-button").click();
    await expect(message).toContainText(
      "Could not reactivate your membership. Please try again or contact support.",
    );
    await expect(page.locator(".reactivate-membership-button")).not.toBeDisabled();
  });
});
