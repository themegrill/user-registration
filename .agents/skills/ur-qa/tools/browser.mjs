// Reusable browser steps that are the same for every PR: open the QA site, pay in the PayPal sandbox, prepare a paid member.
// Never add the steps of one feature or PR here. Run from a folder where @playwright/test is installed, such as the Free repository root.
import {existsSync,mkdirSync,readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {homedir} from 'node:os';
import {join,resolve} from 'node:path';
import {fileURLToPath,pathToFileURL} from 'node:url';
import {address,publicIp,reserved,wp} from './site.mjs';

export const PASSWORD='Qa-Pass-123!x';
const PAGE_TIMEOUT=30_000, PAYPAL_TIMEOUT=120_000, SETTLE_TIMEOUT=30_000;
const visible=locator=>locator.first().isVisible().catch(()=>false);
const onPayPal=page=>new URL(page.url()).hostname.endsWith('paypal.com');

/** Opens the QA site in a browser, also through a new tunnel. `errors` collects page errors and files that did not load. */
export async function open(siteName) {
  const {chromium}=createRequire(join(process.cwd(),'package.json'))('@playwright/test');
  const site=reserved(siteName), base=address(site), {hostname}=new URL(base), errors=[];
  const args=hostname.endsWith('.trycloudflare.com')?[`--host-resolver-rules=MAP ${hostname} ${await publicIp(hostname)}`]:[];
  const browser=await chromium.launch({args});
  const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1280,height:1000},locale:'en-US'}), page=await context.newPage();
  page.setDefaultTimeout(PAGE_TIMEOUT);
  page.on('requestfailed',request=>{if(/\.(js|css)(\?|$)/.test(request.url())) errors.push('Not loaded: '+request.url().slice(0,150));});
  page.on('pageerror',error=>errors.push(error.message.slice(0,200)));
  return {site,base,browser,page,errors};
}

/** Sandbox buyer from the environment or ~/.ur-qa/keys.json. Never printed. */
function buyer() {
  const file=join(homedir(),'.ur-qa/keys.json'), saved=existsSync(file)?JSON.parse(readFileSync(file,'utf8')).paypal:{};
  const email=process.env.UR_QA_PAYPAL_EMAIL||saved?.email, password=process.env.UR_QA_PAYPAL_PASSWORD||saved?.password;
  if(!email||!password) throw Error('Add the PayPal sandbox buyer. See references/payments-setup.md.');
  return {email,password};
}

/** On a PayPal sandbox page, signs in and approves until PayPal sends the buyer back. */
export async function payWithPayPal(page) {
  const who=buyer(), email=page.locator('#email'), password=page.locator('#password'), next=page.locator('#btnNext'), signIn=page.locator('#btnLogin');
  const confirm=page.locator('#payment-submit-btn, #confirmButtonTop, [data-testid=submit-button-initial], button:has-text("Agree & Subscribe"), button:has-text("Pay Now"), button:has-text("Agree and Continue"), button:has-text("Continue"), button:has-text("Subscribe")');
  // PayPal swaps its screens in place and keeps the hidden ones in the page, so go by the visible button and retry.
  const step=action=>action().catch(()=>{}), quick={timeout:3000};
  for(const end=Date.now()+PAYPAL_TIMEOUT;onPayPal(page)&&Date.now()<end;) {
    if(await visible(next)) await step(async()=>{await email.fill(who.email,quick);await next.click(quick);await next.waitFor({state:'hidden'});});
    else if(await visible(signIn)) await step(async()=>{
      // One-time checkouts show both fields at once, with the member's own address already filled in.
      if(await visible(email)) await email.fill(who.email,quick).catch(()=>{});
      await password.fill(who.password,quick);await signIn.click(quick);await signIn.waitFor({state:'hidden'});
    });
    else if(await visible(confirm)) await step(()=>confirm.first().click(quick));
    await page.waitForTimeout(500);
  }
  if(onPayPal(page)) throw Error('Still on PayPal: '+await page.title());
  await page.waitForLoadState('load');
}

/** Prepares a member who paid with PayPal, as the starting point of a case. It is setup, never proof that signup works. */
export async function paidMember(siteName,user,plan) {
  const {site,base,browser,page,errors}=await open(siteName), evidence=resolve(process.env.UR_QA_EVIDENCE||'.'), report={member:user};
  const stored=()=>JSON.parse(wp(site,['eval-file',fileURLToPath(new URL('./qa-member.php',import.meta.url)),user]));
  try {
    await page.goto(base+'/registration/');
    for(const [name,value] of Object.entries({user_login:user,user_email:user+'@example.com',user_pass:PASSWORD,user_confirm_password:PASSWORD})) {
      const field=page.locator(`[name=${name}]`);
      if(await field.count()) await field.first().fill(value);
    }
    await page.locator(`input[name=urm_membership][value="${plan}"]`).check({force:true});
    const radio=page.locator('input[name=urm_payment_method][value=paypal]').first();
    if(await radio.isVisible()) await radio.check({force:true});
    else await page.locator('label[for="ur-membership-paypal"], label:has(#ur-membership-paypal)').first().click();
    await page.locator('button.ur-submit-button').first().click();
    await page.waitForURL(/paypal\.com/,{timeout:PAGE_TIMEOUT*2});
    await payWithPayPal(page);
    // The gateway may report back a little later, so give the member time to settle.
    Object.assign(report,stored());
    const pending=()=>[...report.subscriptions||[],...report.orders||[]].some(row=>row.status==='pending');
    for(const end=Date.now()+SETTLE_TIMEOUT;pending()&&Date.now()<end;) {await page.waitForTimeout(3000);Object.assign(report,stored());}
    if(pending()||!(report.subscriptions||[]).some(row=>['active','trial'].includes(row.status))) throw Error('Paid at PayPal, but the member is not active on the site');
  } catch(error) {
    report.stopped=error.message.split('\n')[0];
    process.exitCode=1;
  } finally {
    mkdirSync(evidence,{recursive:true});
    report.screenshot=join(evidence,user+'.png');
    await page.screenshot({path:report.screenshot,fullPage:true}).catch(()=>{});
    await browser.close();
  }
  return {...report,errors};
}

if(import.meta.url===pathToFileURL(process.argv[1]||'').href) {
  const [cmd,siteName,user,plan]=process.argv.slice(2);
  if(cmd!=='member'||!siteName||!/^[a-z0-9]+$/.test(user||'')||!/^\d+$/.test(plan||'')) throw Error('Use: browser.mjs member SITE@RUN USER PLAN_ID');
  console.log(JSON.stringify(await paidMember(siteName,user,plan),null,1));
}
