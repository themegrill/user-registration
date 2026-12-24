import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Existing membership tables are never detected as missing (isolated PHP) @fresh @membership", async () => {
  await runSecurityRegression("membership-table-detection", 12);
});
