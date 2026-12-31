import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Registrations posted from another site are refused (isolated PHP) @fresh", async () => {
  await runSecurityRegression("cross-site-registration", 8);
});
