import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Send paywall Social Connect buttons through the login page (isolated PHP) @fresh @security @content-restriction", async () => {
  await runSecurityRegression("paywall-social-links", 6);
});
