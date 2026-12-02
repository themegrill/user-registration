import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Stripe 3DS subscription signup orders complete via invoice webhook and backfill (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("stripe-3ds-pending-order", 46);
});
