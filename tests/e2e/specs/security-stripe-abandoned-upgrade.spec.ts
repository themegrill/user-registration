import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("An abandoned Stripe plan change keeps the old plan and never refunds or cancels its subscription (isolated PHP) @fresh @membership", async () => {
  await runSecurityRegression("stripe-abandoned-upgrade", 16);
});
