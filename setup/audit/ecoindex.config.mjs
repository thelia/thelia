// Lighthouse configuration of the eco-design measure (`node setup/audit/lighthouse.mjs config --preset ecoindex`
// copies it next to the Lighthouse CI configuration it writes). It is the configuration the EcoIndex plugin of
// Lighthouse ships for Lighthouse CI (lighthouse-plugin-ecoindex-core, https://github.com/cnumr/lighthouse-plugin-ecoindex):
// a desktop browser of 1920 x 1080 without throttling, the plugin and its gatherers, which count the DOM elements
// (SVG children left out), the requests and the transferred bytes the EcoIndex is computed from. The page is not
// scrolled: the plugin scrolls in its own Puppeteer script, which Lighthouse CI runs before the measured load and
// which setup/audit/sign-in.cjs replaces. An image loaded lazily below the first screen is not counted, as for a
// visitor who does not scroll; ecoindex.fr, which scrolls to the bottom, counts it.
//
// Three settings are changed, so the figures are those of a first visit by a current browser on a standard screen:
// - the storage is reset before every run, as in the performance measure: each run downloads the page and its
//   assets again instead of reading them from the cache of the previous run (the plugin keeps the storage);
// - the device pixel ratio is 1, the one of the EcoIndex protocol, so the images chosen from a srcset are those
//   of a standard screen;
// - the user agent is the desktop Chrome of Lighthouse: the plugin sends the word "desktop" as its user agent, and
//   a server that picks a format by browser (Google Fonts does) answers it with what an unknown browser gets,
//   uncompressed TrueType fonts instead of WOFF2 (2026-12-02: about 70 KiB per font, 350 KiB on the home page).
//
// The plugin is imported from the directory this file is copied to: install it there with Lighthouse CI.
import { userAgents } from 'lighthouse/core/config/constants.js';
import config from 'lighthouse-plugin-ecoindex-core/helpers/custom-config';

export default {
  ...config,
  settings: {
    ...config.settings,
    disableStorageReset: false,
    emulatedUserAgent: userAgents.desktop,
    screenEmulation: { ...config.settings.screenEmulation, deviceScaleFactor: 1 },
  },
};
