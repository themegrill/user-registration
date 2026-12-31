import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Deleting a user removes only their own uploads (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("profile-picture-ownership", 58);
});
