import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Log files are guarded and emails are masked (isolated PHP) @fresh", async () => {
  await runSecurityRegression("log-file-protection", 8);
});
