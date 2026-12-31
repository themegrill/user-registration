import { test } from "@playwright/test";
import { runSecurityRegression, withWordPressCore } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Show smart tag values as typed (isolated PHP) @fresh", async () => {
	test.setTimeout(120_000);
	await withWordPressCore((core) =>
		runSecurityRegression("smart-tag-text-values", 69, core)
	);
});
