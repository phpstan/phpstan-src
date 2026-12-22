import { defineConfig } from '@playwright/test';

export default defineConfig({
	testMatch: 'screenshots.spec.js',
	snapshotPathTemplate: 'screenshots/{arg}{ext}',
	// every scenario runs in the same directory
	workers: 1,
	timeout: 60_000,
	forbidOnly: !!process.env.CI,
	reporter: [['list'], ['html', { open: 'never' }]],
	expect: {
		// the default 0.2 does not tell cyan from blue
		toHaveScreenshot: { threshold: 0.05 },
	},
	use: {
		browserName: 'chromium',
		viewport: { width: 1000, height: 800 },
		deviceScaleFactor: 1,
		launchOptions: { args: ['--font-render-hinting=none', '--disable-lcd-text'] },
	},
});
