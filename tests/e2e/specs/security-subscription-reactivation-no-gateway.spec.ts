import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Fix - Reactivate admin-assigned and bank subscriptions without a payment gateway (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("subscription-reactivation-no-gateway", 4);
});
