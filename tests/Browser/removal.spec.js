import { test, expect } from '@playwright/test';
import { signIn, diagnostics } from './session.js';

// ADR 316: the full removal is prepared on the Plugins page. This test never deletes the plugin: in the CI the
// plugin directory is the checkout itself. Deleting with and without a preparation is checked on the built package.
test('the full removal is asked, prepared and taken back on the Plugins page', async ({ page }) => {
  await signIn(page);
  await page.goto('/wp-admin/plugins.php');
  const plugin = page.locator('tr[data-slug="uop-core"]');
  const prepare = page.getByRole('button', { name: 'Prepare the full removal', exact: true });
  const takeBack = page.getByRole('button', { name: 'Take back', exact: true });
  await plugin.getByRole('link', { name: 'Activate UOP Core', exact: true }).click();
  await expect(plugin.getByRole('link', { name: 'Deactivate UOP Core', exact: true })).toBeVisible();
  await expect(prepare).toHaveCount(0);
  await expect(takeBack).toHaveCount(0);

  // The question changes nothing; the way back is one click.
  await plugin.getByRole('link', { name: 'Full removal', exact: true }).click();
  await expect(prepare).toBeVisible();
  await expect(page.locator('body')).toContainText('User accounts stay');
  await expect(page.locator('body')).not.toContainText(diagnostics);
  await page.getByRole('link', { name: 'Cancel', exact: true }).click();
  await expect(prepare).toHaveCount(0);
  await expect(takeBack).toHaveCount(0);

  // Prepared: the page says until when, on every visit, and offers the way back.
  await plugin.getByRole('link', { name: 'Full removal', exact: true }).click();
  await prepare.click();
  await expect(page).toHaveURL(/\/wp-admin\/plugins\.php$/);
  await expect(takeBack).toBeVisible();
  await expect(page.locator('body')).toContainText('The full removal of UOP Core is prepared until');
  await expect(page.locator('body')).not.toContainText(diagnostics);
  await page.reload();
  await expect(takeBack).toBeVisible();
  await page.goto('/wp-admin/index.php');
  await expect(takeBack).toHaveCount(0);

  // Taken back: nothing is prepared any more.
  await page.goto('/wp-admin/plugins.php');
  await takeBack.click();
  await expect(page).toHaveURL(/\/wp-admin\/plugins\.php$/);
  await expect(takeBack).toHaveCount(0);
  await expect(page.locator('body')).not.toContainText(diagnostics);
  await plugin.getByRole('link', { name: 'Deactivate UOP Core', exact: true }).click();
  await expect(plugin.getByRole('link', { name: 'Activate UOP Core', exact: true })).toBeVisible();
});
