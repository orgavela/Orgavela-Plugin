import { expect } from '@playwright/test';

// Authenticate through WordPress; its delayed login autofocus can interrupt
// synthetic typing. The browser context shares this request's real cookies.
export async function signIn(page) {
  const loginPage = await page.request.get('/wp-login.php');
  const login = await page.request.post('/wp-login.php', {
    form: {
      log: process.env.WP_ADMIN_USER || 'uop_test_admin',
      pwd: process.env.WP_ADMIN_PASSWORD,
      testcookie: '1',
      redirect_to: new URL('/wp-admin/', loginPage.url()).href,
    },
  });
  expect(login.ok()).toBeTruthy();
  expect(login.url()).toMatch(/\/wp-admin\//);
}

export const diagnostics = /Fatal error:|Warning:|Notice:|Deprecated:|Failed checks:/;
