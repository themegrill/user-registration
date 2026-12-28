import { test } from "@playwright/test";
import { runSecurityRegression } from "../support/security";

// This spec executes the isolated PHP regression; it does not mutate a live site.
test("Drop restricted Elementor sections from saved post content (isolated PHP) @fresh @security", async () => {
  await runSecurityRegression("elementor-restricted-section-save", 6);
});
