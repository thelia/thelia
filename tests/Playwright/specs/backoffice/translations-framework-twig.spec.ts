import { expect, test, type Locator, type Page } from '@playwright/test';
import { loginAdmin } from '../../helpers/admin';
import { ddevMysql } from '../../helpers/db';

/**
 * Covers the browser side of the translation screen of a theme translated by the framework
 * translator (`bo-symfony-translations`): search, "missing only" filter, changed rows only in
 * the request, and the check of the variables and plural forms.
 *
 * The save request is answered by the test (204, the page stays), so nothing is written to the shop,
 * except by the "missing only" test which needs one translated text and empties it afterwards.
 */
const SAVE_PATH = '**/admin/configuration/translations/framework';

type Row = { index: number; id: string; reference: string; missing: boolean };

test.describe('Back-office — theme translations (BO Twig)', () => {
  test.skip(
    (process.env.BO_TEMPLATE ?? 'default-twig') !== 'default-twig',
    'BO Twig only.',
  );
  // A test of this file takes at least 52 s on the CI server, out of the 60 s of the default.
  test.describe.configure({ timeout: 180_000 });

  let sent: Record<string, string>[] = [];
  let rows: Row[] = [];

  test.beforeEach(async ({ page }) => {
    sent = [];

    await loginAdmin(page);
    await page.route(SAVE_PATH, async (route) => {
      const body = new URLSearchParams(route.request().postData() ?? '');
      sent.push(JSON.parse(body.get('changes') ?? 'null'));
      await route.fulfill({ status: 204 });
    });

    await openScreen(page);
  });

  /** Flexy ships no Czech catalogue, so the list holds texts that miss a translation. */
  async function openScreen(page: Page): Promise<void> {
    const languageId = await ddevMysql("SELECT id FROM lang WHERE locale = 'cs_CZ'");
    await page.goto(`/admin/configuration/translations?item_to_translate=fo&item_name=flexy&edit_language_id=${languageId}`);
    // The debug toolbar of the dev shop covers the save button of this long page.
    await page.addStyleTag({ content: '.sf-toolbar, [id^="sfwdt"], .sf-minitoolbar { display: none !important; }' });
    await expect(allRows(page).first()).toBeVisible();

    rows = await allRows(page).evaluateAll((elements) =>
      elements.map((element, index) => ({
        index,
        id: (element as HTMLElement).dataset.id ?? '',
        reference: (element as HTMLElement).dataset.reference ?? '',
        missing: (element as HTMLElement).dataset.missing === '1',
      })),
    );

    // The controller is loaded after the page: type until the filter answers.
    await expect(async () => {
      await search(page).fill('no text holds this');
      await expect(shownCount(page)).toHaveText('0', { timeout: 500 });
    }).toPass();
    await search(page).fill('');

    // Tells whether the submit of the form was blocked, once its own listeners have run.
    await page.evaluate(() => {
      window.addEventListener('submit', (event) => {
        document.body.dataset.submitBlocked = String(event.defaultPrevented);
      });
    });
  }

  /** Writes one translation in the shop, the only save of this file that reaches the server. */
  async function saveInShop(page: Page, row: Row, translation: string): Promise<void> {
    await page.unroute(SAVE_PATH);
    await field(page, row).fill(translation);
    // The save drops the compiled translations: the page that follows builds them again, 14 s on the CI server.
    await Promise.all([page.waitForEvent('load', { timeout: 60_000 }), save(page, 60_000)]);
    await openScreen(page);
  }

  test('the search narrows the rows to the texts and translations that hold it', async ({ page }) => {
    const target = plainRows()[0];

    await search(page).fill(target.id.toUpperCase());

    await expect(allRows(page).nth(target.index)).toBeVisible();
    const texts = await visibleRows(page).allTextContents();
    expect(texts.length).toBeLessThan(rows.length);
    for (const text of texts) {
      expect(text.toLowerCase()).toContain(target.id.toLowerCase());
    }
    await expect(shownCount(page)).toHaveText(String(texts.length));

    // What the editor just typed is searched too.
    await search(page).fill('');
    await field(page, plainRows()[1]).fill('Zyxwv marker');
    await search(page).fill('zyxwv');

    await expect(visibleRows(page)).toHaveCount(1);
    await expect(visibleRows(page)).toHaveAttribute('data-id', plainRows()[1].id);

    await search(page).fill('');
    await expect(visibleRows(page)).toHaveCount(rows.length);
    await expect(shownCount(page)).toHaveText(String(rows.length));
  });

  test('"missing only" shows the missing rows and combines with the search', async ({ page }) => {
    test.slow();
    // Each language the shop holds is either complete or empty: translate one text to get both.
    const target = plainRows()[0];
    await saveInShop(page, target, 'Playwright translation');

    try {
      const missing = rows.filter((row) => row.missing);
      const translated = rows.find((row) => !row.missing);
      expect(missing.length).toBeGreaterThan(0);
      expect(translated?.id).toBe(target.id);

      await page.getByTestId('framework-translations-missing-only').check();

      await expect(visibleRows(page)).toHaveCount(missing.length);
      await expect(shownCount(page)).toHaveText(String(missing.length));
      await expect(page.locator('[data-testid="framework-translation-row"][data-missing="0"]:visible')).toHaveCount(0);

      await search(page).fill(translated!.id);
      await expect(allRows(page).nth(translated!.index)).toBeHidden();

      await page.getByTestId('framework-translations-missing-only').uncheck();
      await expect(allRows(page).nth(translated!.index)).toBeVisible();
    } finally {
      await search(page).fill('');
      await page.getByTestId('framework-translations-missing-only').uncheck();
      await saveInShop(page, rows.find((row) => row.id === target.id)!, '');
    }
  });

  test('the save sends the changed rows only, hidden ones included', async ({ page }) => {
    const [first, second, reverted] = plainRows();
    const original = await field(page, reverted).inputValue();

    await field(page, first).fill('First change');
    await field(page, second).fill('Second change');
    await field(page, reverted).fill('Typed then undone');
    await field(page, reverted).fill(original);
    await search(page).fill('second change');
    await expect(allRows(page).nth(first.index)).toBeHidden();

    await save(page);

    await expect.poll(() => sent).toEqual([{ [first.id]: 'First change', [second.id]: 'Second change' }]);
  });

  test('a translation that drops or adds a variable is flagged and not sent', async ({ page }) => {
    const target = rows.find((row) => /%\w+%?|\{\w+\}/.test(row.reference) && !row.reference.includes('|'))!;
    expect(target).toBeDefined();
    const variables = target.reference.match(/%[A-Za-z_]\w*%?|\{[A-Za-z_]\w*\}/g)!;

    await field(page, target).fill('No variable here');

    await expect(field(page, target)).toHaveClass(/is-invalid/);
    await expect(feedback(page, target)).toContainText(variables[0]);
    await save(page);
    await expectBlocked(page);

    await field(page, target).fill(`${variables.join(' ')} %unexpected%`);
    await expect(field(page, target)).toHaveClass(/is-invalid/);
    await save(page);
    await expectBlocked(page);
    expect(sent).toEqual([]);

    await field(page, target).fill(`Fixed ${variables.join(' ')}`);
    await expect(field(page, target)).not.toHaveClass(/is-invalid/);
    await expect(feedback(page, target)).toHaveText('');
    await save(page);
    await expect.poll(() => sent).toEqual([{ [target.id]: `Fixed ${variables.join(' ')}` }]);
  });

  test('a plural text translated without its forms is flagged and not sent', async ({ page }) => {
    const target = rows.find((row) => row.reference.includes('|'))!;
    expect(target).toBeDefined();
    const variables = [...new Set(target.reference.match(/%[A-Za-z_]\w*%?|\{[A-Za-z_]\w*\}/g) ?? [])].join(' ');

    await field(page, target).fill(`One form only ${variables}`);

    await expect(field(page, target)).toHaveClass(/is-invalid/);
    await save(page);
    await expectBlocked(page);
    expect(sent).toEqual([]);
  });

  test('a save blocked by a row the search hides brings that row back', async ({ page }) => {
    const target = rows.find((row) => /%\w+%?/.test(row.reference) && !row.reference.includes('|'))!;
    const other = plainRows()[0];

    await field(page, target).fill('No variable here');
    await search(page).fill(other.id);
    await expect(allRows(page).nth(target.index)).toBeHidden();

    await save(page);

    await expectBlocked(page);
    await expect(allRows(page).nth(target.index)).toBeVisible();
    await expect(field(page, target)).toBeFocused();
    await expect(shownCount(page)).toHaveText(String(await visibleRows(page).count()));
  });

  /** Rows whose text carries no variable nor plural form: any translation of them is accepted. */
  function plainRows(): Row[] {
    return rows.filter((row) => !/[%{|]/.test(row.reference) && row.id.length > 8);
  }
});

function allRows(page: Page): Locator {
  return page.getByTestId('framework-translation-row');
}

function visibleRows(page: Page): Locator {
  return page.locator('[data-testid="framework-translation-row"]:visible');
}

function field(page: Page, row: Row): Locator {
  return allRows(page).nth(row.index).getByTestId('framework-translation-input');
}

function feedback(page: Page, row: Row): Locator {
  return allRows(page).nth(row.index).locator('.invalid-feedback');
}

function search(page: Page): Locator {
  return page.getByTestId('framework-translations-search');
}

function shownCount(page: Page): Locator {
  return page.locator('[data-bo-symfony-translations-target="shownCount"]');
}

async function save(page: Page, timeout?: number): Promise<void> {
  await page.evaluate(() => delete document.body.dataset.submitBlocked);
  await page.locator('#translation_form button[name="save_mode"][value="stay"]').click({ timeout });
}

async function expectBlocked(page: Page): Promise<void> {
  await expect(page.locator('body')).toHaveAttribute('data-submit-blocked', 'true');
}
