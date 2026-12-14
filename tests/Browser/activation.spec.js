import { test, expect } from '@playwright/test';
import { signIn, diagnostics } from './session.js';

test('web activation and deactivation complete without PHP diagnostics', async ({ page }) => {
  await signIn(page);
  await page.goto('/wp-admin/plugins.php');
  const plugin = page.locator('tr[data-slug="uop-core"]');
  await plugin.getByRole('link', { name: 'Activate UOP Core', exact: true }).click();
  await expect(plugin.getByRole('link', { name: 'Deactivate UOP Core', exact: true })).toBeVisible();
  await expect(page.locator('body')).not.toContainText(diagnostics);
  await plugin.getByRole('link', { name: 'Deactivate UOP Core', exact: true }).click();
  await expect(plugin.getByRole('link', { name: 'Activate UOP Core', exact: true })).toBeVisible();
});
