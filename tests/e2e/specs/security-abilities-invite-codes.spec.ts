import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("AI invite codes check dates and roles, leave protected codes alone, move a code only after the field is saved and need Allow Changes to be read (isolated PHP) @fresh @security", async () => {
	await runSecurityRegression("abilities-invite-codes", 46);
});
