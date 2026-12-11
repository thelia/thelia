import { spawnSync } from 'node:child_process';
import { expect, type Page } from '@playwright/test';
import { ddevMysql } from './db';
import { DEMO } from './customer-group';
import { parseAmount } from './group-pricing';
import { PL_PREFIX, type PriceList } from './price-list';

/** Helpers of the quantity-tier specs: lists that apply to every buyer and the tier combination rule of the shop. */
const PROJECT_ROOT = new URL('../../../', import.meta.url).pathname;
const CONSOLE_COMMAND = process.env.CONSOLE_COMMAND?.split(' ') ?? ['ddev', 'exec', 'php', 'bin/console'];

export type TierPolicy = 'lowest' | 'tier' | 'compose';

function uniqueSuffix(): string {
  return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 7)}`;
}

/** A list flagged "for every buyer": no group, no customer assigned. */
export async function createEveryoneList(title = 'E2E list for everyone'): Promise<PriceList> {
  const code = `${PL_PREFIX}all-${uniqueSuffix()}`;
  await ddevMysql(`
    INSERT INTO price_list (code, currency_id, priority, exclusive, active, for_everyone, created_at, updated_at)
    VALUES ('${code}', ${DEMO.currencyId}, 100, 0, 1, 1, NOW(), NOW());
  `);
  const id = Number(await ddevMysql(`SELECT id FROM price_list WHERE code = '${code}'`));
  await ddevMysql(`INSERT INTO price_list_i18n (id, locale, title) VALUES (${id}, 'en_US', '${title}')`);
  return { id, code };
}

export async function everyoneFlagOf(listId: number): Promise<boolean> {
  return (await ddevMysql(`SELECT for_everyone FROM price_list WHERE id = ${listId}`)) === '1';
}

/** What the shop stores as its tier combination rule (the value, `''` when absent). */
export async function storedTierPolicy(): Promise<string> {
  return ddevMysql(`SELECT value FROM config WHERE name = 'price_list_tier_policy'`);
}

/** Written through the console, which drops the shared configuration snapshot like the back-office does. */
export function writeTierPolicy(policy: string): void {
  const [command, ...base] = CONSOLE_COMMAND;
  const result = spawnSync(command, [...base, 'thelia:config', 'set', 'price_list_tier_policy', policy, '--env=dev'], { cwd: PROJECT_ROOT, encoding: 'utf8' });
  if (0 !== result.status) throw new Error(`could not write the tier rule: ${result.stderr || result.stdout}`);
}

/** The unit price and quantity stored on the lines of the latest order of a customer. */
export async function orderLinesOf(email: string): Promise<{ quantity: number; price: number; taxedPrice: number }[]> {
  const out = await ddevMysql(`
    SELECT op.quantity, op.price, op.price + IFNULL((SELECT SUM(amount) FROM order_product_tax t WHERE t.order_product_id = op.id), 0)
    FROM order_product op JOIN \`order\` o ON o.id = op.order_id JOIN customer c ON c.id = o.customer_id
    WHERE c.email = '${email.replace(/'/g, "''")}' ORDER BY o.id DESC, op.id`);
  return out.split('\n').filter(Boolean).map((row) => {
    const [quantity, price, taxedPrice] = row.split('\t');
    return { quantity: Number(quantity), price: Number(price), taxedPrice: Number(taxedPrice) };
  });
}

/** A list for every buyer in the given currency. */
export async function createEveryoneListIn(currencyId: number, title = 'E2E list for everyone'): Promise<PriceList> {
  const code = `${PL_PREFIX}all-${uniqueSuffix()}`;
  await ddevMysql(`
    INSERT INTO price_list (code, currency_id, priority, exclusive, active, for_everyone, created_at, updated_at)
    VALUES ('${code}', ${currencyId}, 100, 0, 1, 1, NOW(), NOW());
  `);
  const id = Number(await ddevMysql(`SELECT id FROM price_list WHERE code = '${code}'`));
  await ddevMysql(`INSERT INTO price_list_i18n (id, locale, title) VALUES (${id}, 'en_US', '${title}')`);
  return { id, code };
}

/** One line given as a discount on the catalog price (percent) instead of an absolute price. */
export async function addPriceListPercentLine(listId: number, pseId: number, percent: number, minQuantity: number): Promise<void> {
  await ddevMysql(`
    INSERT INTO price_list_item (price_list_id, product_sale_elements_id, min_quantity, price, discount_percent, created_at, updated_at)
    VALUES (${listId}, ${pseId}, ${minQuantity}, NULL, ${percent}, NOW(), NOW());
  `);
}

export type PriceSnapshot = { promoFlag: string; rows: string };

/** The catalog price rows and the promotion flag of a sale element, to put back after a spec that overrides them. */
export async function snapshotPrice(pseId: number): Promise<PriceSnapshot> {
  return {
    promoFlag: await ddevMysql(`SELECT promo FROM product_sale_elements WHERE id = ${pseId}`),
    rows: await ddevMysql(`SELECT currency_id, price, promo_price FROM product_price WHERE product_sale_elements_id = ${pseId} ORDER BY currency_id`),
  };
}

/** Catalog price and promotion price of the sale element in the default currency, the promotion flag raised. */
export async function putOnPromotion(pseId: number, price: number, promoPrice: number): Promise<void> {
  await ddevMysql(`
    UPDATE product_sale_elements SET promo = 1 WHERE id = ${pseId};
    UPDATE product_price SET price = ${price}, promo_price = ${promoPrice} WHERE product_sale_elements_id = ${pseId} AND currency_id = 1;
  `);
}

export async function restorePrice(pseId: number, snapshot: PriceSnapshot): Promise<void> {
  const statements = [`UPDATE product_sale_elements SET promo = ${snapshot.promoFlag} WHERE id = ${pseId};`];
  for (const row of snapshot.rows.split('\n').filter(Boolean)) {
    const [currencyId, price, promoPrice] = row.split('\t');
    statements.push(`UPDATE product_price SET price = ${price}, promo_price = ${promoPrice} WHERE product_sale_elements_id = ${pseId} AND currency_id = ${currencyId};`);
  }
  await ddevMysql(statements.join('\n'));
}

export type UnitSnapshot = { unitQuantity: string; referenceUnitQuantity: string; unitCode: string };

/** What a sale element says about the unit it is sold in (NULL columns come back as the text NULL). */
export async function snapshotUnit(pseId: number): Promise<UnitSnapshot> {
  const [unitQuantity, referenceUnitQuantity, unitCode] = (
    await ddevMysql(`SELECT unit_quantity, reference_unit_quantity, unit_code FROM product_sale_elements WHERE id = ${pseId}`)
  ).split('\t');
  return { unitQuantity, referenceUnitQuantity, unitCode };
}

/** One unit sold holds one litre, and the page quotes the price per litre. */
export async function sellPerLitre(pseId: number): Promise<void> {
  await ddevMysql(`UPDATE product_sale_elements SET unit_quantity = 1, reference_unit_quantity = 1, unit_code = 'l' WHERE id = ${pseId}`);
}

export async function restoreUnit(pseId: number, snapshot: UnitSnapshot): Promise<void> {
  const value = (column: string) => (column === 'NULL' ? 'NULL' : `'${column.replace(/'/g, "''")}'`);
  await ddevMysql(
    `UPDATE product_sale_elements SET unit_quantity = ${value(snapshot.unitQuantity)}, reference_unit_quantity = ${value(snapshot.referenceUnitQuantity)}, unit_code = ${value(snapshot.unitCode)} WHERE id = ${pseId}`,
  );
}

/** The text the product page prints for a price per litre, in English: `€474.00 / l`. */
export function perLitreText(amount: number): string {
  return `€${amount.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} / l`;
}

/** The VAT percent the product is sold with in France, read from its tax rule (`PricePercentTaxType`). */
export async function vatPercentOf(productId: number): Promise<number> {
  const encoded = await ddevMysql(`
    SELECT t.serialized_requirements FROM product p
    JOIN tax_rule_country trc ON trc.tax_rule_id = p.tax_rule_id AND trc.country_id = 64
    JOIN tax t ON t.id = trc.tax_id WHERE p.id = ${productId}`);
  return Number(JSON.parse(Buffer.from(encoded, 'base64').toString('utf8')).percent);
}

/** The untaxed amount with the VAT of the product added, to the cent. */
export function withVat(untaxed: number, vatPercent: number): number {
  return Math.round(untaxed * (100 + vatPercent)) / 100;
}

/** Marks the order as paid, the status an invoice is issued from (the cheque module leaves it unpaid). */
export async function markOrderPaid(reference: string): Promise<void> {
  await ddevMysql(`UPDATE \`order\` SET status_id = (SELECT id FROM order_status WHERE code = 'paid') WHERE ref = '${reference.replace(/'/g, "''")}'`);
}

export async function orderIdOf(reference: string): Promise<number> {
  return Number(await ddevMysql(`SELECT id FROM \`order\` WHERE ref = '${reference.replace(/'/g, "''")}'`));
}

/** Text of a PDF, read by poppler's `pdftotext` (layout kept, so a table row stays on one line). */
export function pdfText(pdf: Buffer): string {
  const result = spawnSync('pdftotext', ['-layout', '-', '-'], { input: pdf, encoding: 'utf8' });
  if (0 !== result.status) throw new Error(`pdftotext failed: ${result.stderr}`);
  return result.stdout;
}

/** Quantity and unit price printed on every line of the cart, in the order the cart lists them. */
export async function cartLines(page: Page): Promise<{ quantity: number; amount: number }[]> {
  const items = page.locator('.CartItem');
  await expect(items.first()).toBeVisible();
  const lines: { quantity: number; amount: number }[] = [];
  for (const item of await items.all()) {
    lines.push({
      quantity: Number(await item.locator('.CartItem-quantity input').inputValue()),
      amount: parseAmount(await item.locator('.CartItem-price span[dir="ltr"]').first().innerText()),
    });
  }
  return lines;
}
