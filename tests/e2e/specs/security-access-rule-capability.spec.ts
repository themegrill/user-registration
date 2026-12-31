import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Only a site manager can write content access rules (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("access-rule-capability", 14);
});
