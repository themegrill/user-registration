import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("A content rule stays locked when all of its membership plans are unpublished (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("unpublished-plan-restriction", 4);
});
