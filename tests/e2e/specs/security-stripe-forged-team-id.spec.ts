import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Fix - Ignore a client-supplied team_id on the Stripe subscription, confirmation and renewal steps (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("stripe-forged-team-id", 10);
});
