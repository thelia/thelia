import { expect, test, type Browser, type BrowserContext, type Page } from '@playwright/test';
import { addCurrentProductToCart, cartItem, expectCartItemCount, gotoCart, gotoProduct, setQuantity } from '../helpers/cart';
import { placeOrderWithCheque } from '../helpers/checkout';
import { createGroup, registerMember, signedInContext, type CustomerGroup } from '../helpers/customer-group';
import { ensureCustomDeliveryConfigured } from '../helpers/delivery';
import { loginAdmin } from '../helpers/admin';
import { ddevMysql } from '../helpers/db';
import { parseAmount } from '../helpers/group-pricing';
import {
  PL_PREFIX,
  PRODUCTS,
  addPriceListLine,
  cartLineAmount,
  emptyCartOf,
  priceListIdByCode,
  priceListLineCount,
  purgePriceListData,
  remainingPriceListRows,
  restoreStock,
  snapshotStock,
  taxed,
  type StockSnapshot,
} from '../helpers/price-list';
import { createEveryoneList, everyoneFlagOf, orderLinesOf, storedTierPolicy, writeTierPolicy } from '../helpers/price-list-tiers';

/**
 * Price lists, quantity tiers, in the browser: tiers on a list that applies to every buyer, the
 * cart and the product page following the quantity, the merchant's screens, an order placed on a tier.
 * Every spec writes its own data (lists with the e2e-pl- prefix, customers and groups with e2e-cg-) and
 * removes it; no test reads what another one left.
 *
 *  1. visitor: 4 units catalog, 5 units first tier, 10 units second tier, back to 3 units catalog
 *  2. cart: "From N: ... each (M more)" towards the next tier, nothing from the last tier on
 *  3. product page: the price follows the quantity typed, the line in force is marked, the combination switch redraws the table
 *  4. a customer of a non-default group without a list of their own gets the tiers of the list for everyone
 *  5. back-office: the list for everyone, the tier rule, a tier written on every combination of a product
 *  6. an order placed on a tier keeps the unit price of the tier
 *
 * Demo products: the armchair Owen (395.00 untaxed, 1 line per tier on its default combination) and the
 * chair Oliver (two combinations, 340.00 untaxed).
 */
const OWEN = PRODUCTS.owen;
const OLIVER = { slug: 'oliver', productRef: 'PROD015', pseIds: [55, 56], price: 340, whiteValueId: 13, otherValueId: 9, attributeId: 1 };
const TIERS = [{ from: 5, price: 90 }, { from: 10, price: 85 }];
/** The back-office speaks the language of the admin account (French here), so its texts are matched in both languages. */
const CAPTURE_DIR = process.env.CAPTURE_DIR;

async function owenTiers(): Promise<void> {
  const list = await createEveryoneList();
  for (const tier of TIERS) await addPriceListLine(list.id, OWEN.pseId, tier.price, tier.from);
}

async function addOwenToCart(page: Page, quantity: number): Promise<void> {
  await gotoProduct(page, OWEN.slug);
  await setQuantity(page, quantity);
  await addCurrentProductToCart(page);
  await gotoCart(page);
  await expectCartItemCount(page, 1);
}

/** Types a quantity in the field of the cart line and waits for the live round-trip to settle. */
async function typeCartQuantity(page: Page, quantity: number): Promise<void> {
  const input = cartItem(page, 0).locator('.CartItem-quantity input');
  await input.fill(String(quantity));
  await input.dispatchEvent('change');
  await input.blur();
  await page.waitForLoadState('networkidle').catch(() => {});
}

async function expectLineAmount(page: Page, expected: number): Promise<void> {
  await expect.poll(async () => cartLineAmount(page, /owen/i), { timeout: 15_000, message: `unit price of the cart line` }).toBe(expected);
}

async function capture(page: Page, name: string): Promise<void> {
  if (!CAPTURE_DIR) return;
  await page.screenshot({ path: `${CAPTURE_DIR}/${name}.png`, fullPage: true });
}

/** A phone-sized context, to read the same screens where the theme's mobile layout applies. */
async function onPhone(browser: Browser, work: (page: Page) => Promise<void>): Promise<void> {
  const context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US', viewport: { width: 390, height: 844 } });
  try {
    await work(await context.newPage());
  } finally {
    await context.close();
  }
}

test.describe('Price lists: quantity tiers', () => {
  let stock: StockSnapshot;
  let originalPolicy: string;
  const contexts: BrowserContext[] = [];

  test.beforeAll(async () => {
    test.setTimeout(240_000);
    await ensureCustomDeliveryConfigured();
    await purgePriceListData();
    stock = await snapshotStock([OWEN.pseId]);
    originalPolicy = await storedTierPolicy();
  });

  test.afterAll(async () => {
    for (const context of contexts) await context.close();
    await restoreStock(stock);
    if (originalPolicy !== '' && (await storedTierPolicy()) !== originalPolicy) writeTierPolicy(originalPolicy);
    await purgePriceListData();
    expect(await remainingPriceListRows()).toEqual({ lists: 0, lines: 0, assignments: 0, restrictions: 0, overrides: 0, customers: 0, shopMode: 0 });
  });

  test.afterEach(async () => {
    await ddevMysql(`DELETE FROM price_list_i18n WHERE id IN (SELECT id FROM price_list WHERE code LIKE '${PL_PREFIX}%')`);
    await ddevMysql(`DELETE FROM price_list WHERE code LIKE '${PL_PREFIX}%'`);
  });

  test('1. a visitor pays the catalog under 5 units, 90 from 5, 85 from 10, and the catalog again back at 3', async ({ page }) => {
    await owenTiers();
    await addOwenToCart(page, 4);
    await expectLineAmount(page, taxed(OWEN.price));
    await typeCartQuantity(page, 5);
    await expectLineAmount(page, taxed(90));
    await typeCartQuantity(page, 10);
    await expectLineAmount(page, taxed(85));
    await typeCartQuantity(page, 3);
    await expectLineAmount(page, taxed(OWEN.price));
    // The figure is the cart's, not the page's: it survives a reload.
    await gotoCart(page);
    await expectLineAmount(page, taxed(OWEN.price));
  });

  test('2. the cart announces the next tier from the line quantity and says nothing from the last tier on', async ({ page, browser }) => {
    await owenTiers();
    await addOwenToCart(page, 3);
    const note = cartItem(page, 0).locator('[data-cart-item-next-tier]');

    await expect(note).toContainText(`From 5: €${taxed(90).toFixed(2)}`);
    await expect(note).toContainText('(2 more)');
    await capture(page, 'cart-3-units-1440');
    await typeCartQuantity(page, 7);
    await expect(note).toContainText(`From 10: €${taxed(85).toFixed(2)}`);
    await expect(note).toContainText('(3 more)');
    await capture(page, 'cart-7-units-1440');
    await typeCartQuantity(page, 9);
    await expect(note).toContainText('(1 more)');
    await typeCartQuantity(page, 10);
    await expectLineAmount(page, taxed(85));
    await expect(cartItem(page, 0).locator('[data-cart-item-next-tier]')).toHaveCount(0);
    await typeCartQuantity(page, 12);
    await expectLineAmount(page, taxed(85));
    await expect(cartItem(page, 0).locator('[data-cart-item-next-tier]')).toHaveCount(0);

    if (CAPTURE_DIR) {
      await onPhone(browser, async (phone) => {
        await addOwenToCart(phone, 7);
        await expect(cartItem(phone, 0).locator('[data-cart-item-next-tier]')).toContainText(/From 10:[\s\S]*\(3 more\)/);
        await capture(phone, 'cart-7-units-390');
      });
    }
  });

  test('3. the product page prices the quantity typed, marks the tier in force and redraws the table per combination', async ({ page, browser }) => {
    const list = await createEveryoneList();
    await addPriceListLine(list.id, OLIVER.pseIds[0], 300, 5);
    await addPriceListLine(list.id, OLIVER.pseIds[0], 280, 10);
    await addPriceListLine(list.id, OLIVER.pseIds[1], 320, 3);
    await addPriceListLine(list.id, OLIVER.pseIds[1], 310, 6);
    await addPriceListLine(list.id, OLIVER.pseIds[1], 250, 12);

    await gotoProduct(page, OLIVER.slug);
    const block = page.locator('.PseSelector-price').first();
    const amount = block.locator('strong span[dir="ltr"]').first();
    const tiers = block.locator('[data-testid="price-tiers"] li');
    const active = block.locator('[data-testid="price-tiers"] li[data-active="true"]');
    await expect(tiers).toHaveCount(2);
    await expect(tiers.nth(0)).toHaveAttribute('data-min-quantity', '5');
    await expect(tiers.nth(1)).toHaveAttribute('data-min-quantity', '10');

    await setQuantity(page, 12);
    await expect.poll(async () => parseAmount(await amount.innerText())).toBe(taxed(280));
    await expect(active).toHaveCount(1);
    await expect(active).toHaveAttribute('data-min-quantity', '10');
    await expect(active).toContainText('Your price');
    await capture(page, 'product-qty-12-1440');

    await setQuantity(page, 2);
    await expect.poll(async () => parseAmount(await amount.innerText())).toBe(taxed(OLIVER.price));
    await expect(active).toHaveCount(0);
    await expect(block.locator('.PriceBlock-tierActive')).toHaveCount(0);

    // The other combination brings its own table.
    await page
      .locator(`button[data-live-action-param="updateCurrentCombination"][data-live-attr-param="${OLIVER.attributeId}"][data-live-value-param="${OLIVER.otherValueId}"]`)
      .first()
      .click();
    await expect(page.locator('.PseSelector-price [data-testid="price-tiers"] li[data-min-quantity="12"]')).toBeVisible({ timeout: 15_000 });
    const other = page.locator('.PseSelector-price [data-testid="price-tiers"] li');
    await expect(other).toHaveCount(3);
    await expect(other.nth(0)).toHaveAttribute('data-min-quantity', '3');
    await expect(page.locator('.PseSelector-price [data-testid="price-tiers"] li[data-min-quantity="5"]')).toHaveCount(0);
    await setQuantity(page, 7);
    await expect.poll(async () => parseAmount(await page.locator('.PseSelector-price strong span[dir="ltr"]').first().innerText())).toBe(taxed(310));
    await expect(page.locator('.PseSelector-price li[data-active="true"]')).toHaveAttribute('data-min-quantity', '6');

    // Back to the first combination: its table again, driven by the quantity still typed.
    await page
      .locator(`button[data-live-action-param="updateCurrentCombination"][data-live-attr-param="${OLIVER.attributeId}"][data-live-value-param="${OLIVER.whiteValueId}"]`)
      .first()
      .click();
    await expect(page.locator('.PseSelector-price [data-testid="price-tiers"] li[data-min-quantity="10"]')).toBeVisible({ timeout: 15_000 });
    await expect(page.locator('.PseSelector-price [data-testid="price-tiers"] li[data-min-quantity="3"]')).toHaveCount(0);

    if (CAPTURE_DIR) {
      await onPhone(browser, async (phone) => {
        await gotoProduct(phone, OLIVER.slug);
        await setQuantity(phone, 12);
        await expect(phone.locator('.PseSelector-price li[data-active="true"]')).toHaveCount(1);
        await capture(phone, 'product-qty-12-390');
      });
    }
  });

  test('4. a customer of a non-default group with no list of their own gets the tiers of the list for everyone', async ({ browser }) => {
    await owenTiers();
    const group: CustomerGroup = await createGroup();
    const customer = await registerMember(browser, group.id);
    const signed = await signedInContext(browser, customer);
    contexts.push(signed.context);
    await emptyCartOf(customer.email);
    await addOwenToCart(signed.page, 4);
    await expectLineAmount(signed.page, taxed(OWEN.price));
    await typeCartQuantity(signed.page, 5);
    await expectLineAmount(signed.page, taxed(90));
    await typeCartQuantity(signed.page, 10);
    await expectLineAmount(signed.page, taxed(85));
  });

  test.describe('5. back-office', () => {
    let admin: Page;

    test.beforeAll(async ({ browser }) => {
      const context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US', viewport: { width: 1440, height: 900 } });
      contexts.push(context);
      admin = await context.newPage();
      await loginAdmin(admin);
    });

    test('a list created with the box "for all buyers" is flagged and shown as a badge in the list screen', async () => {
      const code = `${PL_PREFIX}bo-all-${Date.now().toString(36)}`;
      await admin.goto('/admin/pricing/price-lists');
      await admin.getByTestId('price-list-create-button').click();
      const dialog = admin.locator('#price-list-create-modal');
      await expect(dialog).toBeVisible();
      await dialog.locator('input[name$="[code]"]').fill(code);
      await dialog.locator('input[name$="[title]"]').fill(`E2E ${code}`);
      await dialog.locator('select[name$="[currency_id]"]').selectOption({ label: 'EUR' });
      await dialog.locator('input[name$="[for_everyone]"]').check();
      await Promise.all([admin.waitForURL(/\/admin\/pricing\/price-lists\/\d+/), dialog.getByTestId('price-list-create-submit').click()]);
      const id = await priceListIdByCode(code);
      expect(id).not.toBeNull();
      expect(await everyoneFlagOf(id as number)).toBe(true);

      await admin.goto('/admin/pricing/price-lists');
      const row = admin.getByTestId('datatable-price-lists-row').filter({ hasText: code });
      await expect(row).toContainText(/\bAll\b|\bTous\b/);
      await capture(admin, 'bo-list-for-everyone');
    });

    test('the tier rule is set to "lowest price wins" then put back to its value', async () => {
      const original = await storedTierPolicy();
      await admin.goto('/admin/pricing/price-lists');
      await admin.locator('#price-list-tier-policy-lowest').check();
      await Promise.all([admin.waitForURL(/\/admin\/pricing\/price-lists/), admin.getByTestId('price-list-tier-policy-submit').click()]);
      expect(await storedTierPolicy()).toBe('lowest');
      await expect(admin.locator('#price-list-tier-policy-lowest')).toBeChecked();
      await capture(admin, 'bo-tier-rule-lowest');

      await admin.locator(`#price-list-tier-policy-${original || 'tier'}`).check();
      await Promise.all([admin.waitForURL(/\/admin\/pricing\/price-lists/), admin.getByTestId('price-list-tier-policy-submit').click()]);
      expect(await storedTierPolicy()).toBe(original || 'tier');
      await expect(admin.locator(`#price-list-tier-policy-${original || 'tier'}`)).toBeChecked();
    });

    test('a tier entered for a product with two combinations is written on both, and both lines are listed', async () => {
      const list = await createEveryoneList('E2E product entry');
      await admin.goto(`/admin/pricing/price-lists/${list.id}?tab=lines`);
      const form = admin.getByTestId('price-list-product-add-form');
      await form.locator('input[name="product_ref"]').fill(OLIVER.productRef);
      await form.locator('input[name="min_quantity"]').fill('10');
      await form.locator('input[name="price"]').fill('85');
      await Promise.all([admin.waitForURL(/price-lists\/\d+/), form.getByTestId('price-list-product-add-submit').click()]);
      await expect(admin.getByText(/\b2 (lines created|lignes créées)/)).toBeVisible();
      expect(await priceListLineCount(list.id)).toBe(2);
      await admin.goto(`/admin/pricing/price-lists/${list.id}?tab=lines`);
      const table = admin.getByTestId('price-list-lines-table');
      await expect(table).toContainText('PROD015-0');
      await expect(table).toContainText('PROD015-1');
      await expect(admin.getByTestId('price-list-lines-total')).toContainText('2');
      // Entered again from the same quantity: refused as a whole, nothing is written or changed.
      await form.locator('input[name="product_ref"]').fill(OLIVER.productRef);
      await form.locator('input[name="min_quantity"]').fill('10');
      await form.locator('input[name="price"]').fill('80');
      await Promise.all([admin.waitForURL(/price-lists\/\d+/), form.getByTestId('price-list-product-add-submit').click()]);
      await expect(admin.getByTestId('bo-flash-danger')).toContainText(/A tier from this quantity already exists|a déjà un palier à partir de cette quantité/);
      expect(await priceListLineCount(list.id)).toBe(2);
    });
  });

  test('6. an order placed on the tier of 10 units keeps the unit price of the tier', async ({ browser }) => {
    await owenTiers();
    const customer = await registerMember(browser, null);
    const signed = await signedInContext(browser, customer);
    contexts.push(signed.context);
    const page = signed.page;
    await addOwenToCart(page, 10);
    await expectLineAmount(page, taxed(85));

    const reference = await placeOrderWithCheque(page, customer.email);
    expect(reference).not.toBe('');
    const lines = await orderLinesOf(customer.email);
    expect(lines).toHaveLength(1);
    expect(lines[0].quantity).toBe(10);
    expect(lines[0].price).toBe(85);
    expect(lines[0].taxedPrice).toBe(taxed(85));

    // The list can change afterwards: the order page of the account still prints the unit price of the tier.
    await ddevMysql(`DELETE FROM price_list_item WHERE price_list_id IN (SELECT id FROM price_list WHERE code LIKE '${PL_PREFIX}%')`);
    await page.goto('/account/orders');
    await page.locator('main a[href^="/account/order/"]').first().click();
    await expect(page).toHaveURL(/\/account\/order\/\d+/);
    await expect(page.locator('main')).toContainText(taxed(85).toFixed(2));
  });
});
