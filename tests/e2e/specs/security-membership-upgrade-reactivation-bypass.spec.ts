import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Fix - Block unpaid membership upgrade via empty gateways and mismatched reactivation order (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("membership-upgrade-reactivation-bypass", 24);
});
