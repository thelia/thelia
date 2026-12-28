import { test, expect } from '@playwright/test';
import { loginAdmin } from '../../helpers/admin';
import { VariableListPage } from '../../poms/backoffice/variable-list-page';

test.describe('Back-office — variable list (BO Twig)', () => {
  test.skip(
    (process.env.BO_TEMPLATE ?? 'default-twig') !== 'default-twig',
    'BO Twig only — switch the back-office template to default-twig and re-run with BO_TEMPLATE=default-twig.',
  );

  test.beforeEach(async ({ page }) => {
    await loginAdmin(page);
  });

  test('variable list page loads', async ({ page }) => {
    const list = new VariableListPage(page);
    await list.goto();
    await list.expectLoaded();
  });

  test('demo dataset shows at least one variable row', async ({ page }) => {
    const list = new VariableListPage(page);
    await list.goto();
    await expect(list.rows.first()).toBeVisible({ timeout: 10_000 });
    expect(await list.rows.count()).toBeGreaterThan(0);
  });

  test('update-values form wraps the datatable', async ({ page }) => {
    const list = new VariableListPage(page);
    await list.goto();
    await expect(list.updateValuesSubmit).toBeVisible();

    // The form itself is empty, the grid holding its own sort form: the values and the
    // save button belong to it through their `form` attribute.
    await expect(list.updateValuesForm).toBeAttached();
    await expect(page.locator('[data-testid^="variable-inline-value-"]').first()).toBeVisible();
    const attached = await list.updateValuesForm.evaluate((element) => {
      const form = element as HTMLFormElement;
      const fields = [...document.querySelectorAll<HTMLInputElement>('[data-testid^="variable-inline-value-"]')];
      const submit = document.querySelector<HTMLButtonElement>('[data-testid="variable-update-values-submit"]');

      return {
        orphans: fields.filter((field) => field.form !== form).length,
        unsent: fields.filter((field) => !new FormData(form).has(field.name)).length,
        submit: submit?.form === form,
        token: new FormData(form).has('_token'),
      };
    });
    expect(attached).toEqual({ orphans: 0, unsent: 0, submit: true, token: true });
  });

  test('create button opens the create modal', async ({ page }) => {
    const list = new VariableListPage(page);
    await list.goto();
    await list.createButton.click();
    await expect(list.createForm).toBeVisible();
    await expect(list.createSubmit).toBeVisible();
  });

  test('inline value input is editable when row is not secured/env-overridden', async ({ page }) => {
    const list = new VariableListPage(page);
    await list.goto();
    const firstInlineInput = page.locator('[data-testid^="variable-inline-value-"]').first();
    await expect(firstInlineInput).toBeVisible();
    await expect(firstInlineInput).toBeEditable();
  });
});
