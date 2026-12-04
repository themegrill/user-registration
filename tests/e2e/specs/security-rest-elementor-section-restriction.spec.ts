import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Keep restricted Elementor section text out of REST post bodies (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("rest-elementor-section-restriction", 10);
});
