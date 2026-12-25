import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Fix restricted page-builder pages staying public (isolated PHP) @fresh @security @content-restriction", async () => {
  await runSecurityRegression("builder-page-restriction", 30);
});
