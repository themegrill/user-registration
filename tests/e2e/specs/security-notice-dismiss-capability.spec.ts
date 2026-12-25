import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Require capability and an allow-listed nonce to dismiss admin notices (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("notice-dismiss-capability", 12);
});
