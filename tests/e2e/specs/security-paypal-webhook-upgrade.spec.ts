import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("A PayPal checkout is fulfilled only by a matching first payment and upgrades finish once (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("paypal-webhook-upgrade", 217);
});
