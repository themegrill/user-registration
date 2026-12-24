import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Count paywall free reads apart for each period (isolated PHP) @fresh @security @content-restriction", async () => {
  await runSecurityRegression("paywall-meter", 11);
});
