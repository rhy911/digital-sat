import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

const rootDir = dirname(fileURLToPath(import.meta.url));
const testPort = process.env.TEST_PORT || '8001';
const baseURL = process.env.APP_URL || `http://127.0.0.1:${testPort}`;

const sharedEnv = {
  APP_ENV: 'testing',
  APP_KEY: process.env.APP_KEY || 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
  APP_URL: baseURL,
  DB_CONNECTION: 'mysql',
  DB_HOST: process.env.DB_HOST || '127.0.0.1',
  DB_PORT: process.env.DB_PORT || '3306',
  DB_DATABASE: process.env.TEST_DB_DATABASE || 'sat_app_testing',
  DB_USERNAME: process.env.DB_USERNAME || 'root',
  DB_PASSWORD: process.env.DB_PASSWORD ?? '',
  MAIL_MAILER: 'array',
  QUEUE_CONNECTION: 'database',
  COMMERCE_ENABLED: process.env.COMMERCE_ENABLED ?? 'true',
  COMMERCE_PAYMENTS_ENABLED: process.env.COMMERCE_PAYMENTS_ENABLED ?? 'false',
};

export default defineConfig({
  testDir: './tests/Browser',
  timeout: 30000,
  fullyParallel: false,
  workers: 1,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 2 : 0,
  reporter: [
    ['list'],
    ['html', { open: 'never' }]
  ],
  use: {
    baseURL,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'off',
  },
  projects: [
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'] },
    },
  ],
  webServer: {
    command: `php artisan migrate --force --env=testing && php artisan db:seed --force --env=testing && npx concurrently -k "php artisan serve --port=${testPort} --no-reload --env=testing" "php artisan queue:work database --sleep=1 --tries=1 --env=testing"`,
    url: baseURL,
    cwd: rootDir,
    reuseExistingServer: false,
    timeout: 120000,
    env: sharedEnv,
  },
});
