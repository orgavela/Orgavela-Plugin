import { copyFileSync, mkdirSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

// The disposable WordPress under WP_ROOT answers its own update checks while the browser tests run.
export default function offline() {
  if (!process.env.WP_ROOT) {
    console.log('WP_ROOT is not set: WordPress may ask api.wordpress.org during the browser tests.');
    return;
  }
  const folder = join(process.env.WP_ROOT, 'wp-content', 'mu-plugins');
  const target = join(folder, 'uop-no-outgoing-requests.php');
  mkdirSync(folder, { recursive: true });
  copyFileSync(fileURLToPath(new URL('./no-outgoing-requests.php', import.meta.url)), target);
  return () => rmSync(target, { force: true });
}
