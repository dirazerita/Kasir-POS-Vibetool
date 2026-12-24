import { defineConfig } from '@playwright/test'

export default defineConfig({
  testDir: 'e2e', timeout: 60000, fullyParallel: true, workers: 3, retries: 0, reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: { baseURL: 'http://127.0.0.1:8123', locale: 'id-ID', viewport: { width: 1280, height: 800 }, screenshot: 'only-on-failure', trace: 'retain-on-failure', launchOptions: process.env.CHROMIUM_PATH ? { executablePath: process.env.CHROMIUM_PATH, args: ['--no-sandbox'] } : {} },
  webServer: { command: 'sh e2e/server.sh', url: 'http://127.0.0.1:8123/', reuseExistingServer: false, stdout: 'ignore', stderr: 'ignore' },
})
