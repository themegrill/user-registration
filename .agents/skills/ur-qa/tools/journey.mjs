// Drives one member journey with a real PayPal sandbox payment, then prints what the site stored.
// Run it from a folder where @playwright/test is installed, such as the Free repository root.
import {existsSync,mkdirSync,readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {homedir} from 'node:os';
import {join,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
import {address,find,publicIp,wp} from './site.mjs';

const PASSWORD='Qa-Pass-123!x', PAGE_TIMEOUT=30_000, PAYPAL_TIMEOUT=120_000, SETTLE_TIMEOUT=30_000;
const [action,siteName,user,plan,gateway='paypal']=process.argv.slice(2);
if(!['signup','renew','cancel','access'].includes(action)||!siteName||!/^[a-z0-9]+$/.test(user||'')||(action==='signup'&&!/^\d+$/.test(plan||'')))
  throw Error('Use: journey.mjs signup SITE USER PLAN_ID [paypal] | renew|cancel|access SITE USER');

const {chromium}=createRequire(join(process.cwd(),'package.json'))('@playwright/test');
const site=find(siteName), base=address(site), evidence=resolve(process.env.UR_QA_EVIDENCE||'.');
mkdirSync(evidence,{recursive:true});
const member=(...args)=>JSON.parse(wp(site,['eval-file',fileURLToPath(new URL('./qa-member.php',import.meta.url)),user,...args]));
const shot=name=>page.screenshot({path:join(evidence,`${user}-${action}-${name}.png`),fullPage:true});
const visible=locator=>locator.first().isVisible().catch(()=>false);
const onPayPal=()=>new URL(page.url()).hostname.endsWith('paypal.com');

/** Sandbox buyer from the environment or ~/.ur-qa/keys.json. Never printed. */
function buyer() {
  const file=join(homedir(),'.ur-qa/keys.json'), saved=existsSync(file)?JSON.parse(readFileSync(file,'utf8')).paypal:{};
  const email=process.env.UR_QA_PAYPAL_EMAIL||saved?.email, password=process.env.UR_QA_PAYPAL_PASSWORD||saved?.password;
  if(!email||!password) throw Error('Add the PayPal sandbox buyer. See references/payments-setup.md.');
  return {email,password};
}

async function login() {
  await page.goto(base+'/my-account/');
  await page.fill('#username',user);
  await page.fill('#password',PASSWORD);
  await page.locator('.user-registration-form-login [type=submit]').first().click();
  await page.locator('.user-registration-MyAccount-navigation').first().waitFor();
}

/** Signs in to PayPal and approves until PayPal sends the buyer back. */
async function approve() {
  const who=buyer(), email=page.locator('#email'), password=page.locator('#password'), next=page.locator('#btnNext'), signIn=page.locator('#btnLogin');
  const confirm=page.locator('#payment-submit-btn, #confirmButtonTop, [data-testid=submit-button-initial], button:has-text("Agree & Subscribe"), button:has-text("Pay Now"), button:has-text("Agree and Continue"), button:has-text("Continue"), button:has-text("Subscribe")');
  // PayPal swaps its screens in place and keeps the hidden ones in the page, so go by the visible button and retry.
  const step=action=>action().catch(()=>{}), quick={timeout:3000};
  for(const end=Date.now()+PAYPAL_TIMEOUT;onPayPal()&&Date.now()<end;) {
    if(await visible(next)) await step(async()=>{await email.fill(who.email,quick);await next.click(quick);await next.waitFor({state:'hidden'});});
    else if(await visible(signIn)) await step(async()=>{await password.fill(who.password,quick);await signIn.click(quick);await signIn.waitFor({state:'hidden'});});
    else if(await visible(confirm)) await step(()=>confirm.first().click(quick));
    await page.waitForTimeout(500);
  }
  if(onPayPal()) {await shot('stuck-on-paypal');throw Error('Still on PayPal: '+await page.title());}
  await page.waitForLoadState('load');
}

/** Clicks submit, then waits for the gateway, the thank-you page or a message. */
async function submit() {
  await page.locator('button.ur-submit-button, .membership-upgrade-button').first().click();
  const message=page.locator('.user-registration-error:visible, .ur-message:visible, #ur-submit-message-node:visible, .urm-error:visible');
  await Promise.race([page.waitForURL(/paypal\.com|thank-you/,{timeout:PAGE_TIMEOUT*2}),message.first().waitFor({timeout:PAGE_TIMEOUT*2})]).catch(()=>{});
  report.message=(await message.allInnerTexts()).join(' ').trim().slice(0,300)||undefined;
  report.sentToPayPal=onPayPal();
  if(onPayPal()) await approve();
}

async function chooseGateway() {
  const radio=page.locator(`input[name=urm_payment_method][value="${gateway}"]`).first();
  if(!await radio.count()) {await shot('no-gateway');throw Error('Gateway not offered: '+gateway);}
  if(await radio.isVisible()) await radio.check({force:true});
  else await page.locator(`label[for="ur-membership-${gateway}"], label:has(#ur-membership-${gateway})`).first().click();
}

const openAction=async pattern=>{
  await page.goto(base+'/my-account/ur-membership/');
  const row=page.locator('.membership-row-btn-container').first();
  await row.waitFor();
  if(await visible(row.locator('.menu-trigger'))) await row.locator('.menu-trigger').first().click();
  await row.getByText(pattern).first().click();
};

const journeys={
  async signup() {
    await page.goto(base+'/registration/');
    for(const [name,value] of Object.entries({user_login:user,user_email:user+'@example.com',user_pass:PASSWORD,user_confirm_password:PASSWORD})) {
      const field=page.locator(`[name=${name}]`);
      if(await field.count()) await field.first().fill(value);
    }
    await page.locator(`input[name=urm_membership][value="${plan}"]`).check({force:true});
    await chooseGateway();
    await shot('form');
    await submit();
  },
  async renew() {
    await login();
    await openAction(/renew/i);
    await page.locator('input[name=urm_payment_method]').first().waitFor({state:'attached'});
    await chooseGateway();
    await submit();
  },
  async cancel() {
    await login();
    await openAction(/cancel/i);
    await page.locator('.swal2-confirm').first().click();
    await page.waitForLoadState('networkidle');
    report.message=(await page.locator('.swal2-popup:visible, .ur-toaster:visible, .user-registration-error:visible').allInnerTexts()).join(' ').trim().slice(0,300)||undefined;
  },
  async access() {},
};

async function resolverRules() {
  const host=new URL(base).hostname;
  if(!host.endsWith('.trycloudflare.com')) return [];
  return [`--host-resolver-rules=MAP ${host} ${await publicIp(host)}`];
}

const browser=await chromium.launch({args:await resolverRules()}), context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1280,height:1000},locale:'en-US'}), page=await context.newPage(), report={action,member:user,errors:[]};
page.setDefaultTimeout(PAGE_TIMEOUT);
page.on('requestfailed',request=>{if(/\.(js|css)(\?|$)/.test(request.url())) report.errors.push('Not loaded: '+request.url().slice(0,150));});
page.on('pageerror',error=>report.errors.push(error.message.slice(0,200)));
try {
  await journeys[action]();
  report.endedAt=page.url().split('?')[0];
  await shot('end');
  if(action==='cancel') {await page.goto(base+'/my-account/ur-membership/');report.shown=(await page.locator('.user-registration-MyAccount-content table tbody').first().innerText().catch(()=>'')).replace(/\s+/g,' ').trim();}
  // The gateway may report back a little later, so give the member time to settle.
  let state=member();
  const waiting=action==='cancel'?'active':'pending';
  const pending=()=>[...state.subscriptions||[],...state.orders||[]].some(x=>x.status===waiting);
  for(const end=Date.now()+SETTLE_TIMEOUT;pending()&&Date.now()<end;) {await page.waitForTimeout(3000);state=member();}
  const visitor=await browser.newContext({ignoreHTTPSErrors:true});
  const check=await visitor.newPage();
  await check.goto(base+'/my-account/');
  if(state.roles) {
    await check.fill('#username',user);
    await check.fill('#password',PASSWORD);
    await check.locator('.user-registration-form-login [type=submit]').first().click();
    report.canLogIn=await check.locator('.user-registration-MyAccount-navigation').first().waitFor({timeout:10_000}).then(()=>true,()=>false);
  }
  await check.goto(base+'/qa-members-page/');
  report.seesMemberContent=(await check.locator('body').innerText()).includes('SECRET-MEMBER-CONTENT');
  Object.assign(report,state);
} catch(error) {
  report.failed=error.message.split('\n')[0];
  await shot('failed').catch(()=>{});
  process.exitCode=1;
} finally {
  await browser.close();
  console.log(JSON.stringify(report,null,1));
}
