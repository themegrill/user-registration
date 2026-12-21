import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Paid membership registration does not store the member password in user meta (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("membership-registration-password-meta", 12);
});
