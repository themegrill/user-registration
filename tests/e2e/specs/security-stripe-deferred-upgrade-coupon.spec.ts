import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Deferred Stripe plan change still exposes the coupon for schedule and discount paths (isolated PHP) @fresh @membership", async () => {
  await runSecurityRegression("stripe-deferred-upgrade-coupon", 9);
});
