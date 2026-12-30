import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Guests cannot store thank you page transients (isolated PHP) @fresh", async () => {
  await runSecurityRegression("thank-you-transient", 2);
});
