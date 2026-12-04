import { spawnSync } from 'node:child_process';
import { ddevMysql } from './db';
import { DEMO } from './customer-group';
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
