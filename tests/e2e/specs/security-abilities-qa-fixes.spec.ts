import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("The newest whole-site rule decides, every template can be created and create-form declares its rights (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("abilities-qa-fixes", 6);
});
