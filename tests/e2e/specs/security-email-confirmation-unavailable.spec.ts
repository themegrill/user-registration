import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("No confirmation email is claimed or sent while the email settings stop it (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("email-confirmation-unavailable", 37);
});
