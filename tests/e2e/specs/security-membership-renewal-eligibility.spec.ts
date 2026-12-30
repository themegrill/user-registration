import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Renew only the member's own subscription when it is due (isolated PHP) @fresh @membership", async () => {
  await runSecurityRegression("membership-renewal-eligibility", 28);
});
