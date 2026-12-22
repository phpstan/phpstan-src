# CLI screenshots

Runs the real `bin/phpstan` in a terminal and compares what it prints with the images in [`screenshots/`](screenshots). It covers the errors that prevent the analysis from starting, crashes, results and other commands. The "CLI screenshots" job of the E2E Tests workflow runs it.

Each scenario in [`scenarios.js`](scenarios.js) is a command. It runs in a fresh copy of the [`shop/`](shop) project in a pseudo-terminal 100 columns wide, [xterm.js](https://xtermjs.org/) draws its output, and [Playwright](https://playwright.dev/docs/test-snapshots) takes the screenshot. The project is always copied to `/tmp/shop` and the fonts come from npm, so the images do not depend on the machine.

## Running it

It needs Linux, with PHP 8.4 and Composer dependencies installed.

```bash
cd e2e/cli-screenshots
npm ci
npx playwright install --with-deps --only-shell chromium
npm test                    # all of them
npm test -- -g no-files     # one scenario
npx playwright show-report  # expected, actual and the difference
```

## Accepting a change

When the output changes on purpose, commit the new images with the change. `npm run update` takes them on Linux. Anywhere else, download those from the failed job, whose `cli-screenshots-report` artifact also has the report:

```bash
rm -r e2e/cli-screenshots/screenshots
gh run download <run-id> -R phpstan/phpstan-src -n cli-screenshots -D e2e/cli-screenshots/screenshots
```

Look at each changed image before committing it.

## Adding a scenario

Add it to `scenarios.js`, with a configuration file in `shop/conf/` when it needs one, and take its screenshot. The comment there describes the options for output that differs between runs, like dates.

Not covered, because they take too long or print line numbers of PHPStan's own code: the tip about a slow CI run, the timeout of a parallel worker and stack traces.
