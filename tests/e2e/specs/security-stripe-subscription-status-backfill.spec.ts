import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Fix - Stripe hourly sync stores a membership status and keeps the newest snapshot (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("stripe-subscription-status-backfill", 18);
});
