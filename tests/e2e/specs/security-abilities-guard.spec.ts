import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Roles, payment gateways and protected users are refused by one central guard that every ability uses (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("abilities-guard", 24);
});
