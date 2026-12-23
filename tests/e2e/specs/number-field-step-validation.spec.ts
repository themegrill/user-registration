import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Number field decimal step no longer crashes and counts steps from the minimum (isolated PHP) @fresh @registration", async () => {
	await runSecurityRegression("number-field-step-validation", 23);
});
