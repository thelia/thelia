import { expect, test, type BrowserContext, type Page } from '@playwright/test';
import { auditPage } from '../helpers/a11y';
import { addCurrentProductToCart, cartItem, expectCartItemCount, gotoCart, gotoProduct, selectAttributePse, setQuantity } from '../helpers/cart';
import { placeOrderWithCheque } from '../helpers/checkout';
import { registerMember, signedInContext } from '../helpers/customer-group';
import { ensureCustomDeliveryConfigured } from '../helpers/delivery';
import { loginAdmin } from '../helpers/admin';
import { ddevMysql } from '../helpers/db';
import { parseAmount } from '../helpers/group-pricing';
import { PL_PREFIX, PRODUCTS, addPriceListLine, cartLineAmount, purgePriceListData, remainingPriceListRows, restoreStock, snapshotStock, type StockSnapshot } from '../helpers/price-list';
import {
  addPriceListPercentLine,
  cartLines,
  createEveryoneList,
  createEveryoneListIn,
  markOrderPaid,
  orderIdOf,
  orderLinesOf,
  pdfText,
  perLitreText,
  putOnPromotion,
  restorePrice,
  restoreUnit,
  sellPerLitre,
  snapshotPrice,
  snapshotUnit,
  storedTierPolicy,
  vatPercentOf,
  withVat,
  writeTierPolicy,
  type PriceSnapshot,
  type UnitSnapshot,
  type TierPolicy,
} from '../helpers/price-list-tiers';
import { mailpitDeleteMatching, mailpitMessage, mailpitSearch } from '../helpers/stock';

/**
 * Price lists, quantity tiers: the journeys of a buyer and of a merchant, one test per behaviour, played the
 * way a buyer lives them in the browser. Every test writes its own data (lists with the e2e-pl- prefix,
 * customers with e2e-cg-), and what it changes of the shop (the promotion of a product, the tier rule) is
 * put back.
 *
 *  - two combinations of one product, two cart lines, each on the tiers of its own combination
 *  - two currencies: the cart applies the tiers of the currency being browsed in
 *  - a product on promotion with tiers, under each of the three tier rules: the cart prices it as the rule
 *    says, and the product page shows the very price the cart charges
 *  - a product sold per litre: the price per litre and the struck catalog price follow the tier of the quantity typed
 *  - an order placed on a tier: the invoice and the confirmation e-mail carry the unit price of the tier
 *  - the product page and the cart with its next-tier note pass the accessibility scan
 *  - captures of the screens on a desktop and on a phone (only when CAPTURE_DIR is set)
 *
 * Demo products: the armchair Owen (395.00 untaxed, one combination) and the chair Oliver (two combinations).
 * The criteria "4 units at the catalog price, 5 on the first tier, 10 on the second, back to 3 at the
 * catalog price" is played by price-lists-quantity-tiers.spec.ts.
 */
const OWEN = PRODUCTS.owen;
const OLIVER = { slug: 'oliver', pseIds: [55, 56], attributeId: 1, otherValueId: 9 };
const USD = { id: 2, code: 'USD' };
const CAPTURE_DIR = process.env.CAPTURE_DIR;

async function addToCart(page: Page, slug: string, quantity: number): Promise<void> {
  await gotoProduct(page, slug);
  await setQuantity(page, quantity);
  await addCurrentProductToCart(page);
}

async function typeCartQuantity(page: Page, quantity: number): Promise<void> {
  const input = cartItem(page, 0).locator('.CartItem-quantity input');
  await input.fill(String(quantity));
  await input.dispatchEvent('change');
  await input.blur();
  await page.waitForLoadState('networkidle').catch(() => {});
}

/** The price the product page prints for the quantity typed. */
async function pagePriceFor(page: Page, slug: string, quantity: number): Promise<number> {
  await gotoProduct(page, slug);
  await setQuantity(page, quantity);
  const amount = page.locator('.PseSelector-price').first().locator('strong span[dir="ltr"]').first();
  await expect(amount).toBeVisible();
  // The block is redrawn by a live round-trip after the quantity changes: read it once it is quiet.
  await page.waitForLoadState('networkidle').catch(() => {});
  await expect(page.locator('main [data-loading].opacity-50')).toHaveCount(0, { timeout: 15_000 });
  return parseAmount(await amount.innerText());
}

/**
 * A capture of the whole page or, with `around`, of the band of the page around that element, taken on the
 * full page so that the fixed bars of the theme stay at their own place instead of covering the band.
 */
async function capture(page: Page, name: string, around?: ReturnType<Page['locator']>, margin = 320): Promise<void> {
  if (!CAPTURE_DIR) return;
  const path = `${CAPTURE_DIR}/${name}.png`;
  // The debug toolbar of the dev shop is not part of what a buyer or a merchant sees.
  await page.addStyleTag({ content: '.sf-toolbar, [id^="sfwdt"], .sf-minitoolbar { display: none !important; }' });
  if (!around) {
    await page.screenshot({ path, fullPage: true });
    return;
  }
  await around.evaluate((element) => element.scrollIntoView({ block: 'nearest', inline: 'center', behavior: 'instant' }));
  await page.waitForTimeout(500);
  const box = await around.boundingBox();
  const scrolled = await page.evaluate(() => window.scrollY);
  const width = page.viewportSize()?.width ?? 1440;
  if (!box) throw new Error(`nothing to capture for ${name}`);
  const top = Math.max(0, box.y + scrolled - margin);
  await page.screenshot({ path, fullPage: true, clip: { x: 0, y: top, width, height: box.height + 2 * margin } });
}

test.describe('Price lists: journeys of the quantity tiers', () => {
  let stock: StockSnapshot;
  let originalPolicy: string;
  let originalPrice: PriceSnapshot;
  let originalUnit: UnitSnapshot;
  const contexts: BrowserContext[] = [];
  const mailQueries: string[] = [];

  test.beforeAll(async () => {
    test.setTimeout(240_000);
    await ensureCustomDeliveryConfigured();
    await purgePriceListData();
    stock = await snapshotStock([OWEN.pseId]);
    originalPolicy = await storedTierPolicy();
    originalPrice = await snapshotPrice(OWEN.pseId);
    originalUnit = await snapshotUnit(OWEN.pseId);
  });

  test.afterAll(async () => {
    for (const context of contexts) await context.close();
    for (const query of mailQueries) await mailpitDeleteMatching(query).catch(() => {});
    await restoreStock(stock);
    await restorePrice(OWEN.pseId, originalPrice);
    await restoreUnit(OWEN.pseId, originalUnit);
    if (originalPolicy !== '' && (await storedTierPolicy()) !== originalPolicy) writeTierPolicy(originalPolicy);
    await purgePriceListData();
    expect(await remainingPriceListRows()).toEqual({ lists: 0, lines: 0, assignments: 0, restrictions: 0, overrides: 0, customers: 0, shopMode: 0 });
    expect(await snapshotPrice(OWEN.pseId)).toEqual(originalPrice);
    expect(await snapshotUnit(OWEN.pseId)).toEqual(originalUnit);
  });

  test.afterEach(async () => {
    await ddevMysql(`DELETE FROM price_list_i18n WHERE id IN (SELECT id FROM price_list WHERE code LIKE '${PL_PREFIX}%')`);
    await ddevMysql(`DELETE FROM price_list WHERE code LIKE '${PL_PREFIX}%'`);
  });

  test('two combinations of one product sit in the cart as two lines, each on the tiers of its own combination', async ({ page }) => {
    const list = await createEveryoneList();
    const [first, second] = OLIVER.pseIds;
    await addPriceListLine(list.id, first, 300, 5);
    await addPriceListLine(list.id, first, 280, 10);
    await addPriceListLine(list.id, second, 320, 3);
    await addPriceListLine(list.id, second, 310, 6);
    const vat = await vatPercentOf(15);

    // 5 units of the first combination (first tier 300), 6 of the second (tier of 6: 310; the first
    // combination's tier of 5 would have said 300).
    await addToCart(page, OLIVER.slug, 5);
    await selectAttributePse(page, OLIVER.attributeId, OLIVER.otherValueId);
    await setQuantity(page, 6);
    await addCurrentProductToCart(page);
    await gotoCart(page);
    await expectCartItemCount(page, 2);

    await expect.poll(async () => cartLines(page), { timeout: 15_000 }).toEqual([
      { quantity: 5, amount: withVat(300, vat) },
      { quantity: 6, amount: withVat(310, vat) },
    ]);
  });

  test('a shop in two currencies: the cart applies the tiers entered in the currency being browsed in', async ({ page }) => {
    const currency = await ddevMysql(`SELECT code, visible FROM currency WHERE id = ${USD.id}`);
    expect(currency, 'the second currency of the shop is active and visible').toBe(`${USD.code}\t1`);
    const euro = await createEveryoneList('E2E tiers in EUR');
    await addPriceListLine(euro.id, OWEN.pseId, 90, 5);
    await addPriceListLine(euro.id, OWEN.pseId, 85, 10);
    const dollar = await createEveryoneListIn(USD.id, 'E2E tiers in USD');
    await addPriceListLine(dollar.id, OWEN.pseId, 110, 5);
    await addPriceListLine(dollar.id, OWEN.pseId, 100, 10);
    const vat = await vatPercentOf(OWEN.productId);

    // In euros: the tiers of the euro list.
    await addToCart(page, OWEN.slug, 5);
    await gotoCart(page);
    await expect.poll(async () => cartLineAmount(page, /owen/i), { timeout: 15_000 }).toBe(withVat(90, vat));

    // In dollars: the cart is repriced on the tiers of the dollar list, at the quantity the line holds.
    await page.goto(`/checkout/cart?currency=${USD.code}`);
    await expect(page.locator('.CartItem .CartItem-price').first()).toContainText('$');
    await expect.poll(async () => cartLineAmount(page, /owen/i), { timeout: 15_000 }).toBe(withVat(110, vat));
    await typeCartQuantity(page, 10);
    await expect.poll(async () => cartLineAmount(page, /owen/i), { timeout: 15_000 }).toBe(withVat(100, vat));

    // Back in euros, the tier of 10 units of the euro list.
    await page.goto('/checkout/cart?currency=EUR');
    await expect(page.locator('.CartItem .CartItem-price').first()).toContainText('€');
    await expect.poll(async () => cartLineAmount(page, /owen/i), { timeout: 15_000 }).toBe(withVat(85, vat));
  });

  test.describe('a product on promotion with tiers: catalog 100, promotion 70, 5 units at 90, 10 units at -15%', () => {
    // Quantity 10, no customer discount: the tier is 85 (100 less 15%).
    const expectations: { policy: TierPolicy; untaxed: number; rule: string }[] = [
      { policy: 'lowest', untaxed: 70, rule: 'the lowest of the tier (85) and the promotion (70)' },
      { policy: 'tier', untaxed: 85, rule: 'the tier alone, the promotion does not play' },
      { policy: 'compose', untaxed: 59.5, rule: 'the tier percent applied to the promotion: 70 less 15%' },
    ];

    test.afterEach(async () => {
      await restorePrice(OWEN.pseId, originalPrice);
      if (originalPolicy !== '' && (await storedTierPolicy()) !== originalPolicy) writeTierPolicy(originalPolicy);
    });

    for (const { policy, untaxed, rule } of expectations) {
      test(`rule "${policy}": the cart charges ${rule}, and the product page shows that price`, async ({ page }) => {
        await putOnPromotion(OWEN.pseId, 100, 70);
        const list = await createEveryoneList();
        await addPriceListLine(list.id, OWEN.pseId, 90, 5);
        await addPriceListPercentLine(list.id, OWEN.pseId, 15, 10);
        writeTierPolicy(policy);
        const vat = await vatPercentOf(OWEN.productId);
        const expected = withVat(untaxed, vat);

        const onPage = await pagePriceFor(page, OWEN.slug, 10);
        await addCurrentProductToCart(page);
        await gotoCart(page);
        await expectCartItemCount(page, 1);
        const inCart = await cartLineAmount(page, /owen/i);

        expect(inCart, `unit price of the cart line under the rule "${policy}"`).toBe(expected);
        expect(onPage, 'price of the product page for 10 units equals the cart line').toBe(inCart);
      });
    }
  });

  test('a product sold per litre: the price per litre follows the tier of the quantity typed, and the struck catalog price goes once it is no higher than the price charged', async ({ page }) => {
    const vat = await vatPercentOf(OWEN.productId);
    await sellPerLitre(OWEN.pseId);
    await putOnPromotion(OWEN.pseId, 100, 70);
    writeTierPolicy('tier');
    const list = await createEveryoneList();
    await addPriceListLine(list.id, OWEN.pseId, 90, 5);
    await addPriceListLine(list.id, OWEN.pseId, 100, 10);

    try {
      await gotoProduct(page, OWEN.slug);
      const reference = page.locator('.PseSelector-referencePrice');
      const amount = page.locator('.PseSelector-price').first().locator('strong span[dir="ltr"]').first();
      const struck = page.locator('.PseSelector-originalPrice');
      const expectPrice = async (untaxed: number, struckVisible: boolean) => {
        await expect.poll(async () => parseAmount(await amount.innerText())).toBe(withVat(untaxed, vat));
        await expect(reference).toHaveText(perLitreText(withVat(untaxed, vat)));
        if (struckVisible) await expect(struck).toBeVisible();
        else await expect(struck).toBeHidden();
      };

      await expectPrice(70, true);
      await setQuantity(page, 5);
      await expectPrice(90, true);
      await setQuantity(page, 12);
      await expectPrice(100, false);
      await capture(page, 'product-per-litre-qty-12-1440', reference);
      await setQuantity(page, 3);
      await expectPrice(70, true);
      await setQuantity(page, 1);
      await expectPrice(70, true);
    } finally {
      await restorePrice(OWEN.pseId, originalPrice);
      await restoreUnit(OWEN.pseId, originalUnit);
      if (originalPolicy !== '' && (await storedTierPolicy()) !== originalPolicy) writeTierPolicy(originalPolicy);
    }
  });

  test('an order placed on the tier of 10 units: the invoice and the confirmation e-mail carry the unit price of the tier', async ({ browser }) => {
    test.setTimeout(120_000);
    const list = await createEveryoneList();
    await addPriceListLine(list.id, OWEN.pseId, 90, 5);
    await addPriceListLine(list.id, OWEN.pseId, 85, 10);
    const vat = await vatPercentOf(OWEN.productId);
    const unitPrice = withVat(85, vat).toFixed(2);
    const catalogPrice = withVat(OWEN.price, vat).toFixed(2);

    const customer = await registerMember(browser, null);
    mailQueries.push(`to:${customer.email}`);
    const signed = await signedInContext(browser, customer);
    contexts.push(signed.context);
    await addToCart(signed.page, OWEN.slug, 10);
    const reference = await placeOrderWithCheque(signed.page, customer.email);
    mailQueries.push(`subject:${reference}`);
    expect((await orderLinesOf(customer.email))[0]).toMatchObject({ quantity: 10, price: 85 });

    // The confirmation e-mail, sent when the order is placed.
    let confirmation = (await mailpitSearch(`to:${customer.email}`)).find((message) => message.Subject.includes(reference));
    await expect
      .poll(async () => {
        confirmation = (await mailpitSearch(`to:${customer.email}`)).find((message) => message.Subject.includes(reference));
        return confirmation?.ID ?? '';
      }, { timeout: 20_000, message: 'the confirmation e-mail reaches the mailbox' })
      .not.toBe('');
    const mail = await mailpitMessage((confirmation as { ID: string }).ID);
    expect(mail.Text).toMatch(new RegExp(`Quantity\\s*:\\s*10\\s+Unit price\\s*:\\s*${unitPrice.replace('.', '\\.')}`));
    expect(mail.Text).not.toContain(catalogPrice);

    // The invoice of the customer account, issued once the order is paid.
    await markOrderPaid(reference);
    const orderId = await orderIdOf(reference);
    const response = await signed.context.request.get(`/account/order/pdf/invoice/${orderId}`);
    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toContain('application/pdf');
    const invoice = pdfText(await response.body());
    // The product row: untaxed unit price of the tier, its tax, the taxed unit price, the quantity, the line total.
    const money = (amount: number): string => `${amount.toFixed(2)}\\s*€`;
    const row = invoice.split('\n').find((line) => line.trimStart().startsWith('Owen'));
    expect(row, 'the invoice lists the product').toBeDefined();
    expect(row).toMatch(new RegExp(`${money(85)}\\s+${money(withVat(85, vat) - 85)}\\s+${money(withVat(85, vat))}\\s+10\\s+${money(850)}`));
    expect(invoice).not.toContain(catalogPrice);
  });

  test('the product page with its tier table and the cart with its next-tier note pass the accessibility scan', async ({ page }, testInfo) => {
    const list = await createEveryoneList();
    await addPriceListLine(list.id, OWEN.pseId, 90, 5);
    await addPriceListLine(list.id, OWEN.pseId, 85, 10);

    await gotoProduct(page, OWEN.slug);
    await expect(page.locator('[data-testid="price-tiers"]').first()).toBeVisible();
    // A quantity typed redraws the block: the scan runs on the redrawn one.
    await setQuantity(page, 7);
    await expect(page.locator('.PseSelector-price li[data-active="true"]')).toHaveAttribute('data-min-quantity', '5');
    const product = await auditPage(page, 'product page with tiers', testInfo);

    await addCurrentProductToCart(page);
    await gotoCart(page);
    await expectCartItemCount(page, 1);
    await expect(cartItem(page, 0).locator('[data-cart-item-next-tier]')).toContainText(/From 10:[\s\S]*\(3 more\)/);
    const cart = await auditPage(page, 'cart with the next tier', testInfo);

    expect.soft(product.violations, 'rules violated on the product page').toBe(0);
    expect.soft(cart.violations, 'rules violated on the cart').toBe(0);
  });

  test('captures: product page, cart and back-office screens on a desktop and on a phone', async ({ browser, page }) => {
    test.skip(!CAPTURE_DIR, 'set CAPTURE_DIR to write the captures');
    test.setTimeout(180_000);
    const list = await createEveryoneList('E2E list for everyone');
    await addPriceListLine(list.id, OWEN.pseId, 90, 5);
    await addPriceListLine(list.id, OWEN.pseId, 85, 10);

    const screens = async (view: Page, size: '1440' | '390'): Promise<void> => {
      await gotoProduct(view, OWEN.slug);
      await setQuantity(view, 7);
      await expect(view.locator('.PseSelector-price li[data-active="true"]')).toHaveCount(1);
      await capture(view, `product-tier-table-${size}`, view.locator('[data-testid="price-tiers"]:visible').first());
      await addCurrentProductToCart(view);
      await gotoCart(view);
      await expectCartItemCount(view, 1);
      await expect(cartItem(view, 0).locator('[data-cart-item-next-tier]')).toContainText(/From 10:[\s\S]*\(3 more\)/);
      await capture(view, `cart-next-tier-${size}`);

      await loginAdmin(view);
      await view.goto('/admin/pricing/price-lists');
      await expect(view.getByTestId('datatable-price-lists-row').filter({ hasText: list.code })).toContainText(/\bAll\b|\bTous\b/);
      await capture(view, `bo-tier-rule-${size}`, view.locator('form:has(#price-list-tier-policy-lowest)').first());
      // The audience column of the list is hidden below the "lg" breakpoint of the theme: the badge is then read on the sheet of the list.
      const row = view.getByTestId('datatable-price-lists-row').filter({ hasText: list.code });
      await capture(view, `bo-price-list-all-buyers-badge-${size}`, row);
      await view.goto(`/admin/pricing/price-lists/${list.id}`);
      await expect(view.locator('main')).toContainText(/All buyers|Tous les acheteurs/);
      await capture(view, `bo-price-list-sheet-all-buyers-${size}`, view.locator('main h1').first(), 200);
    };

    await screens(page, '1440');
    const phone = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US', viewport: { width: 390, height: 844 } });
    contexts.push(phone);
    await screens(await phone.newPage(), '390');
  });
});
