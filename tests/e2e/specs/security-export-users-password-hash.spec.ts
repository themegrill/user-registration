import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Users CSV export omits the password hash column (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("export-users-password-hash", 4);
});
