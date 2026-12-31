import { expect, test, type Browser, type BrowserContext, type Page } from "@playwright/test";
import { loginAsAdmin, newVisitor, restNonce } from "../support/wp";
import { BASE_URL, uniqueEmail, uniqueUsername, STRONG_PASSWORD } from "../support/env";

/**
 * Content Restriction has no other Playwright coverage, so this is the first
 * spec for the area. It seeds pages, access rules and a member user directly
 * over the REST API (the admin rule-builder UI is a separate, unasserted
 * surface here) and only drives the browser for the actual front-end
 * visibility check, per the "seed state, click only what is under test" rule.
 */

const stamp = () => Date.now().toString(36);

type Condition = { type: "user_state"; value: "logged-in" | "logged-out" } | { type: "roles"; value: string[] };

type RestPage = { status: number; rendered: string; isProtected: boolean };

/**
 * Everything a test creates, recorded the moment it exists so a failure part
 * way through seeding still gets cleaned up.
 */
class Seed {
  private rules: number[] = [];
  private pages: number[] = [];
  private users: number[] = [];
  private contexts: BrowserContext[] = [];

  constructor(private readonly admin: Page) {}

  async page(title: string, content: string): Promise<number> {
    const id = await adminFetch<{ id: number }>(this.admin, "POST", "/wp-json/wp/v2/pages", { title, content, status: "publish" });
    this.pages.push(id.id);
    return id.id;
  }

  /** access_rule_data in the shape the admin rule-builder saves: a whole-site target carries no 'value'. */
  async rule(
    title: string,
    targetContents: unknown,
    condition: Condition,
    message: string,
    accessControl: "access" | "restrict" = "access",
    redirectUrl = "",
  ): Promise<number> {
    const json = await adminFetch<{ rule: { id: number } }>(this.admin, "POST", "/wp-json/user-registration/v1/content-access-rules", {
      title,
      access_rule_data: {
        enabled: true,
        target_contents: targetContents,
        logic_map: { type: "group", logic_gate: "AND", conditions: [condition] },
        actions: [
          {
            type: redirectUrl ? "redirect" : "message",
            label: redirectUrl ? "Redirect" : "Show Message",
            message,
            redirect_url: redirectUrl,
            access_control: accessControl,
            local_page: "",
            ur_form: "",
            shortcode: { tag: "", args: "" },
          },
        ],
      },
    });
    this.rules.push(json.rule.id);
    return json.rule.id;
  }

  async member(): Promise<string> {
    const username = uniqueUsername("qacrmember");
    const json = await adminFetch<{ id: number }>(this.admin, "POST", "/wp-json/wp/v2/users", {
      username,
      email: uniqueEmail("qacrmember"),
      password: STRONG_PASSWORD,
      roles: ["subscriber"],
    });
    this.users.push(json.id);
    return username;
  }

  track(context: BrowserContext): BrowserContext {
    this.contexts.push(context);
    return context;
  }

  /** Rules go first, so a leftover Whole Site rule can never lock other specs out of the site. */
  async cleanUp(): Promise<void> {
    await Promise.allSettled(this.contexts.map((context) => context.close()));
    const deletions = [
      ...this.rules.map((id) => `/wp-json/user-registration/v1/content-access-rules/${id}?force=true`),
      ...this.pages.map((id) => `/wp-json/wp/v2/pages/${id}?force=true`),
      ...this.users.map((id) => `/wp-json/wp/v2/users/${id}?force=true&reassign=1`),
    ];
    const failures: string[] = [];
    for (const path of deletions) {
      await adminFetch(this.admin, "DELETE", path).catch((error: Error) => failures.push(error.message));
    }
    if (failures.length) throw new Error(`cleanup left data behind:\n${failures.join("\n")}`);
  }
}

async function adminFetch<T = unknown>(admin: Page, method: string, path: string, body?: unknown): Promise<T> {
  const nonce = await restNonce(admin);
  return await admin.evaluate(
    async ({ method, path, body, nonce }) => {
      const res = await fetch(path, {
        method,
        headers: { "Content-Type": "application/json", "X-WP-Nonce": nonce },
        credentials: "same-origin",
        body: body === undefined ? undefined : JSON.stringify(body),
      });
      const text = await res.text();
      if (!res.ok) throw new Error(`${method} ${path} failed: ${res.status} ${text.slice(0, 200)}`);
      return (text ? JSON.parse(text) : null) as T;
    },
    { method, path, body, nonce },
  );
}

/** Runs a test body with a Seed, then always cleans up without hiding the body's own failure. */
async function withSeed(admin: Page, body: (seed: Seed) => Promise<void>): Promise<void> {
  const seed = new Seed(admin);
  let bodyError: unknown = null;
  try {
    await body(seed);
  } catch (error) {
    bodyError = error;
  }
  try {
    await seed.cleanUp();
  } catch (cleanupError) {
    if (!bodyError) throw cleanupError;
  }
  if (bodyError) throw bodyError;
}

/**
 * loginAsAdmin() asserts #wpadminbar, which a subscriber created over the
 * REST API is not guaranteed to see on the front end — that is a separate
 * question from the one this spec asks. Log in and wait for the redirect
 * away from wp-login.php instead.
 */
async function loginAsMember(browser: Browser, seed: Seed, user: string): Promise<BrowserContext> {
  const context = seed.track(await browser.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: true }));
  const page = await context.newPage();
  await page.goto("/wp-login.php");
  // Core focuses a field 200ms after load and may empty the password while doing so, so type after that.
  await page.waitForFunction(() => document.activeElement?.id.startsWith("user_"));
  await page.fill("#user_login", user);
  await page.fill("#user_pass", STRONG_PASSWORD);
  await page.click("#wp-submit");
  // The auth cookie is set on the redirect itself; the page it lands on is not under test.
  await page.waitForURL((url) => !url.pathname.includes("wp-login.php"), { waitUntil: "commit" });
  expect((await context.cookies()).some((cookie) => cookie.name.startsWith("wordpress_logged_in_"))).toBe(true);
  await page.close();
  return context;
}

async function bodyOf(context: BrowserContext, pageId: number): Promise<string> {
  const page = await context.newPage();
  await page.goto(`/?page_id=${pageId}`, { waitUntil: "domcontentloaded" });
  const text = await page.locator("body").innerText();
  await page.close();
  return text;
}

/**
 * The page as the logged-in member gets it from the core REST API, which
 * enforces the same rules through urcr_is_content_access_granted(). restNonce()
 * reads the nonce from a screen a subscriber cannot open, so use core's
 * rest-nonce action instead.
 */
async function restPageAsMember(context: BrowserContext, pageId: number): Promise<RestPage> {
  const page = await context.newPage();
  await page.goto("/");
  const result = await page.evaluate(async (pageId) => {
    const nonceRes = await fetch("/wp-admin/admin-ajax.php?action=rest-nonce", { credentials: "same-origin" });
    if (!nonceRes.ok) throw new Error(`rest-nonce failed: ${nonceRes.status}`);
    const res = await fetch(`/wp-json/wp/v2/pages/${pageId}`, {
      headers: { "X-WP-Nonce": await nonceRes.text() },
      credentials: "same-origin",
    });
    const json = await res.json();
    return {
      status: res.status,
      rendered: (json?.content?.rendered ?? "") as string,
      isProtected: json?.content?.protected === true,
    };
  }, pageId);
  await page.close();
  return result;
}

test.describe("content restriction access rules @fresh", () => {
  /**
   * @area    content-restriction
   * @tier    fresh
   * @guards  1412
   * @source  verify-fix 2026-09-23
   * @why     A rule targeting specific content is resolved separately from a
   *          Whole Site rule, and a restriction from either wins, so a Whole
   *          Site grant for logged-in users must not let a member past a
   *          guests-only page rule. This is the behaviour issue 1412's customer
   *          found surprising; it is deliberate, and the render path and
   *          urcr_is_content_access_granted() must agree on it. Does not assert
   *          the rule-builder UI.
   */
  test("a guests-only page rule keeps members out even when a Whole Site rule lets them in @fresh @content-restriction", async ({
    page,
    browser,
  }) => {
    await loginAsAdmin(page);
    await withSeed(page, async (seed) => {
      const secret = `QA CR secret ${stamp()}`;
      const wholeSiteMarker = `QA CR whole-site marker ${stamp()}`;
      const pageRuleMarker = `QA CR guests-only marker ${stamp()}`;

      const targetPageId = await seed.page(`QA CR guests page ${stamp()}`, secret);
      const otherPageId = await seed.page(`QA CR other page ${stamp()}`, secret);
      await seed.rule("QA CR whole site logged-in", [{ type: "whole_site" }], { type: "user_state", value: "logged-in" }, wholeSiteMarker);
      await seed.rule("QA CR page guests only", [{ type: "wp_pages", value: [String(targetPageId)] }], { type: "user_state", value: "logged-out" }, pageRuleMarker);
      const username = await seed.member();

      const guest = seed.track(await newVisitor(browser));
      expect(await bodyOf(guest, targetPageId)).toContain(secret);
      expect(await bodyOf(guest, otherPageId)).toContain(wholeSiteMarker);

      const member = await loginAsMember(browser, seed, username);
      const memberOnTarget = await bodyOf(member, targetPageId);
      expect(memberOnTarget).toContain(pageRuleMarker);
      expect(memberOnTarget).not.toContain(secret);
      const rest = await restPageAsMember(member, targetPageId);
      expect(rest.status).toBe(200);
      expect(rest.isProtected).toBe(true);
      expect(rest.rendered).not.toContain(secret);
      expect(await bodyOf(member, otherPageId)).toContain(secret);
    });
  });

  /**
   * @area    content-restriction
   * @tier    fresh
   * @guards  1412
   * @source  verify-fix 2026-09-23
   * @why     Letting a Whole Site grant override a page rule (the first attempt
   *          at 1412) exposed a page restricted to one role to every logged-in
   *          user. Guards that leak on both the rendered page and the REST
   *          API. Does not cover membership conditions, which resolve through
   *          the same code path.
   */
  test("a Whole Site rule does not unlock a page restricted to another role @fresh @content-restriction", async ({
    page,
    browser,
  }) => {
    await loginAsAdmin(page);
    await withSeed(page, async (seed) => {
      const secret = `QA CR editors secret ${stamp()}`;
      const pageRuleMarker = `QA CR editors-only marker ${stamp()}`;

      const editorsPageId = await seed.page(`QA CR editors page ${stamp()}`, secret);
      await seed.rule("QA CR whole site logged-in", [{ type: "whole_site" }], { type: "user_state", value: "logged-in" }, `QA CR whole-site marker ${stamp()}`);
      await seed.rule("QA CR page editors only", [{ type: "wp_pages", value: [String(editorsPageId)] }], { type: "roles", value: ["editor"] }, pageRuleMarker);
      const username = await seed.member();

      const member = await loginAsMember(browser, seed, username);
      const memberOnPage = await bodyOf(member, editorsPageId);
      expect(memberOnPage).toContain(pageRuleMarker);
      expect(memberOnPage).not.toContain(secret);
      const rest = await restPageAsMember(member, editorsPageId);
      expect(rest.status).toBe(200);
      expect(rest.isProtected).toBe(true);
      expect(rest.rendered).not.toContain(secret);
    });
  });

  /**
   * @area    content-restriction
   * @tier    fresh
   * @guards  1412
   * @source  verify-fix 2026-09-23
   * @why     The supported way to open one page to guests without locking
   *          members out, and the one the rule editor's hint points to: a
   *          second rule for the same page. Within the page pass a grant wins
   *          over a restriction. Does not assert the hint text itself.
   */
  test("a second rule for the same page lets members in alongside guests @fresh @content-restriction", async ({
    page,
    browser,
  }) => {
    await loginAsAdmin(page);
    await withSeed(page, async (seed) => {
      const secret = `QA CR shared secret ${stamp()}`;

      const sharedPageId = await seed.page(`QA CR shared page ${stamp()}`, secret);
      await seed.rule("QA CR whole site logged-in", [{ type: "whole_site" }], { type: "user_state", value: "logged-in" }, `QA CR whole-site marker ${stamp()}`);
      await seed.rule("QA CR page guests", [{ type: "wp_pages", value: [String(sharedPageId)] }], { type: "user_state", value: "logged-out" }, `QA CR guests marker ${stamp()}`);
      await seed.rule("QA CR page members", [{ type: "wp_pages", value: [String(sharedPageId)] }], { type: "user_state", value: "logged-in" }, `QA CR members marker ${stamp()}`);
      const username = await seed.member();

      const guest = seed.track(await newVisitor(browser));
      expect(await bodyOf(guest, sharedPageId)).toContain(secret);

      const member = await loginAsMember(browser, seed, username);
      expect(await bodyOf(member, sharedPageId)).toContain(secret);
      const rest = await restPageAsMember(member, sharedPageId);
      expect(rest.status).toBe(200);
      expect(rest.isProtected).toBe(false);
      expect(rest.rendered).toContain(secret);
    });
  });

  /**
   * @area    content-restriction
   * @tier    fresh
   * @guards  1412
   * @source  verify-fix 2026-09-23
   * @why     Backs the rule editor's hint for a Restrict rule on a page: a
   *          Whole Site grant does not lift it, but another rule for the same
   *          page that grants access does. Does not assert the hint text.
   */
  test("a Restrict page rule holds against a Whole Site grant until another rule for the page allows access @fresh @content-restriction", async ({
    page,
    browser,
  }) => {
    await loginAsAdmin(page);
    await withSeed(page, async (seed) => {
      const secret = `QA CR restricted secret ${stamp()}`;
      const restrictMarker = `QA CR restrict marker ${stamp()}`;

      const restrictedPageId = await seed.page(`QA CR restricted page ${stamp()}`, secret);
      await seed.rule("QA CR whole site logged-in", [{ type: "whole_site" }], { type: "user_state", value: "logged-in" }, `QA CR whole-site marker ${stamp()}`);
      await seed.rule("QA CR page restrict logged-in", [{ type: "wp_pages", value: [String(restrictedPageId)] }], { type: "user_state", value: "logged-in" }, restrictMarker, "restrict");
      const username = await seed.member();

      const member = await loginAsMember(browser, seed, username);
      const blocked = await bodyOf(member, restrictedPageId);
      expect(blocked).toContain(restrictMarker);
      expect(blocked).not.toContain(secret);
      expect((await restPageAsMember(member, restrictedPageId)).isProtected).toBe(true);

      await seed.rule("QA CR page subscribers", [{ type: "wp_pages", value: [String(restrictedPageId)] }], { type: "roles", value: ["subscriber"] }, `QA CR subscribers marker ${stamp()}`);
      expect(await bodyOf(member, restrictedPageId)).toContain(secret);
      const rest = await restPageAsMember(member, restrictedPageId);
      expect(rest.status).toBe(200);
      expect(rest.isProtected).toBe(false);
      expect(rest.rendered).toContain(secret);
    });
  });

  /**
   * @area    content-restriction
   * @tier    fresh
   * @guards  1412
   * @source  verify-fix 2026-09-24
   * @why     When a page rule and the Whole Site rule both restrict a visitor,
   *          only the page rule's action applies. restrict_whole_site() used to
   *          apply its own restriction on top, overwriting the page rule's
   *          message and firing the restriction hooks twice. Does not count
   *          hook calls or cover archive views.
   */
  test("a page rule's message is kept when the Whole Site rule also restricts the visitor @fresh @content-restriction", async ({
    page,
    browser,
  }) => {
    await loginAsAdmin(page);
    await withSeed(page, async (seed) => {
      const secret = `QA CR double secret ${stamp()}`;
      const pageMarker = `QA CR page-rule message ${stamp()}`;
      const wholeSiteMarker = `QA CR whole-site message ${stamp()}`;

      const pageId = await seed.page(`QA CR double message page ${stamp()}`, secret);
      await seed.rule("QA CR whole site logged-in message", [{ type: "whole_site" }], { type: "user_state", value: "logged-in" }, wholeSiteMarker);
      await seed.rule("QA CR page editors message", [{ type: "wp_pages", value: [String(pageId)] }], { type: "roles", value: ["editor"] }, pageMarker);

      const guest = seed.track(await newVisitor(browser));
      const body = await bodyOf(guest, pageId);
      expect(body).toContain(pageMarker);
      expect(body).not.toContain(wholeSiteMarker);
      expect(body).not.toContain(secret);
    });
  });

  /**
   * @area    content-restriction
   * @tier    fresh
   * @guards  1412
   * @source  verify-fix 2026-09-24
   * @why     Same precedence with a redirecting Whole Site rule: the visitor
   *          stays on the page and gets the page rule's message instead of
   *          being redirected over it. The redirect target is wp-login.php, a
   *          non-content URL, so it can never be restricted into a loop.
   */
  test("a page rule's message is kept over a redirecting Whole Site rule @fresh @content-restriction", async ({
    page,
    browser,
  }) => {
    await loginAsAdmin(page);
    await withSeed(page, async (seed) => {
      const secret = `QA CR redirect secret ${stamp()}`;
      const pageMarker = `QA CR page-rule message ${stamp()}`;

      const pageId = await seed.page(`QA CR double redirect page ${stamp()}`, secret);
      await seed.rule("QA CR whole site logged-in redirect", [{ type: "whole_site" }], { type: "user_state", value: "logged-in" }, "", "access", `${BASE_URL}/wp-login.php?qa_cr_redirected=1`);
      await seed.rule("QA CR page editors message", [{ type: "wp_pages", value: [String(pageId)] }], { type: "roles", value: ["editor"] }, pageMarker);

      const guest = seed.track(await newVisitor(browser));
      const visit = await guest.newPage();
      await visit.goto(`/?page_id=${pageId}`, { waitUntil: "domcontentloaded" });
      expect(visit.url()).not.toContain("qa_cr_redirected");
      const body = await visit.locator("body").innerText();
      expect(body).toContain(pageMarker);
      expect(body).not.toContain(secret);
      await visit.close();
    });
  });

  /**
   * @area    content-restriction
   * @tier    fresh
   * @guards  1953
   * @source  verify-fix 2026-12-25
   * @why     Cleaning the message after shortcodes ran stripped the login
   *          form's fields, so guests could not log in from a restricted page.
   *          The typed message must still lose unsafe markup. Does not cover
   *          the WooCommerce or per-page messages.
   */
  test("a login form in a rule's message works and unsafe markup is removed @fresh @content-restriction", async ({
    page,
    browser,
  }) => {
    await loginAsAdmin(page);
    await withSeed(page, async (seed) => {
      const secret = `QA CR login secret ${stamp()}`;
      const marker = `QA CR login marker ${stamp()}`;
      const unsafe = `<script id="qa-cr-script"></script><svg id="qa-cr-svg" onload="window.qaCr=1"></svg><form id="qa-cr-form"><input name="qa_cr_extra"></form>`;

      const pageId = await seed.page(`QA CR login page ${stamp()}`, secret);
      await seed.rule("QA CR login form message", [{ type: "wp_pages", value: [String(pageId)] }], { type: "user_state", value: "logged-in" }, `<p>${marker}</p>${unsafe}[user_registration_login]`);
      const username = await seed.member();

      const guest = seed.track(await newVisitor(browser));
      const visit = await guest.newPage();
      await visit.goto(`/?page_id=${pageId}`, { waitUntil: "domcontentloaded" });
      const card = visit.locator(".urcr-access-card");
      await expect(card).toContainText(marker);
      await expect(card.locator("#qa-cr-script, #qa-cr-svg, #qa-cr-form, [name=qa_cr_extra]")).toHaveCount(0);

      await card.locator('input[name="username"]').fill(username);
      await card.locator('input[name="password"]').fill(STRONG_PASSWORD);
      await card.locator('[name="login"]').click();
      await expect
        .poll(async () => (await guest.cookies()).some((cookie) => cookie.name.startsWith("wordpress_logged_in_")))
        .toBe(true);
      expect(await bodyOf(guest, pageId)).toContain(secret);
    });
  });
});
