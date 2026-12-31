import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("A Restrict rule that does not match no longer cancels other rules, and existing sites are unchanged until an admin switches (isolated PHP) @fresh @security @content-restriction", async () => {
  await runSecurityRegression("restrict-rule-neutral", 25);
});
