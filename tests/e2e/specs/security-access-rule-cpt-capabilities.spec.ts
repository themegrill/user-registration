import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Editors get no native capability on content access rules (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("access-rule-cpt-capabilities", 12);
});
