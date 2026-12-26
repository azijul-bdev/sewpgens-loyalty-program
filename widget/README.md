This project is for Loyal Genie Beacon. In order to run beacon on every site, we need ability to merge build folder into one script. Besides that, its loaded inside iframe in order for website CSS files not to overwrite beacon's css. Because of this, you will see that CSS files have been imported directly inside component. Code splitting has been disabeld as well, since beacon is loading only single js file.

Since this script is embeded onto website, we need to access publicKey and some other global variables, those are:

**window.publicKey**: well, publicKey added as global from within WordPress/Shopify theme/plugin.
**window.genieExternalUserId**: If user is logged in, we are sending his ID to LoyalGenie.
**window.genieReferralEmail**: email is needed to generate unique referral code for that shop. First we are checking cookie, then window. When user types email in input box, its saved in cookie. If he is logged in WordPress its showing.

Those variables are loaded in WordPress under <head> tag.

Also, under vite.confif.ts, we are using IIFE output so it does not clash with some WP global variables.

## Cookies

## Available Scripts

In the project directory, you can run:

### `pnpm run build`

Builds the app to the `dist` folder.<br />
This is for production environment. It will use api.loyalgenie.io API route.

### `pnpm run build-dev`

Builds the app to the `dist` folder.<br />
This is for dev environment. It will use api-dev.loyalgenie.io API route.

After build, upload to DigitalOcean Spaces. Make sure to deploy to correct env.

### `pnpm run build --prod --stats-json`

After calling this script, call npx webpack-bundle-analyzer dist/stats.json to get the bundle size. We need to do some optimization :)

### Deployment

Work in progress...
