import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Fix - Membership registration data is saved and cleaned without credentials (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("registration-data-secrets", 25);
});
