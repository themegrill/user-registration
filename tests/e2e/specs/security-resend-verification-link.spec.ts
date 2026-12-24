import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("A resend verification link expires, skips verified accounts and is throttled (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("resend-verification-link", 18);
});
