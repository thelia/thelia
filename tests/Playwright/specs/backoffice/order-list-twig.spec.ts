import { test, expect } from '@playwright/test';
import { loginAdmin } from '../../helpers/admin';

test.describe('Back-office — order list (BO Twig)', () => {
  test.skip(
    (process.env.BO_TEMPLATE ?? 'default-twig') !== 'default-twig',
    'BO Twig only.',
  );

  test.beforeEach(async ({ page }) => { await loginAdmin(page); });

  test('orders list loads with status filter and search', async ({ page }) => {
    await page.goto('/admin/orders');
    await expect(page.getByTestId('orders-page')).toBeVisible();
    await expect(page.getByTestId('order-search-form')).toBeVisible();

    // The status filter is one of the advanced filters, folded until asked for.
    await page.getByTestId('order-advanced-toggle').click();
    const statuses = page
      .getByTestId('order-advanced-panel')
      .locator('label', { has: page.locator('input[name="status_ids[]"]') });
    await expect(statuses.first()).toBeVisible();
  });

  test('order status configuration loads', async ({ page }) => {
    await page.goto('/admin/configuration/order-status');
    await expect(page.getByTestId('order-statuses-page')).toBeVisible();
    await expect(page.getByTestId('order-status-create-button')).toBeVisible();
  });
});
