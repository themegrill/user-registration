import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Apply taxonomy content rules saved from a membership (isolated PHP) @fresh @content-restriction", async () => {
  await runSecurityRegression("membership-taxonomy-restriction", 17);
});
