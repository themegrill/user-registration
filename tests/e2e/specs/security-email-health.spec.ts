import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Email Health from-address alignment and probe caching (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("email-health", 33);
});
