import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("captcha switched on without keys is reported and reset keeps protection (isolated PHP)", async () => {
  await runSecurityRegression("captcha-setup", 21);
});
