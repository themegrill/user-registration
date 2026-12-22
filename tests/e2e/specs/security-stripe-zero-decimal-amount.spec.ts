import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Stripe zero-decimal currencies keep coupon and price amounts in major units (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("stripe-zero-decimal-amount", 16);
});
