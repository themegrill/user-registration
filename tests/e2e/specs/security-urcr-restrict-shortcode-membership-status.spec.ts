import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Restrict shortcode unlocks only for an active or trial required plan (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("urcr-restrict-shortcode-membership-status", 12);
});
