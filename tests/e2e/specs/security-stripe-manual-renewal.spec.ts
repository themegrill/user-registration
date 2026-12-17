import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("A manual Stripe renewal charges one period and keeps the days already paid for (isolated PHP) @fresh @membership", async () => {
  await runSecurityRegression("stripe-manual-renewal", 19);
});
