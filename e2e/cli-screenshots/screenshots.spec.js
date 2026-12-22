import { expect, test } from '@playwright/test';
import { scenarios } from './scenarios.js';
import { capture, COLUMNS } from './terminal.js';

for (const [group, groupScenarios] of Object.entries(scenarios)) {
	test.describe(group, () => {
		for (const scenario of groupScenarios) {
			test(`${scenario.name}: ${scenario.title}`, async ({ page }) => {
				const output = await capture(scenario);

				await page.goto(new URL('terminal.html', import.meta.url).href);
				await page.evaluate(([columns, command, text]) => render(columns, command, text), [COLUMNS, scenario.command, output]);
				await expect(page.locator('#terminal')).toHaveScreenshot([group, `${scenario.name}.png`]);
			});
		}
	});
}
