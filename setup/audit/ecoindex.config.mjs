// Lighthouse configuration of the eco-design measure (`node setup/audit/lighthouse.mjs config --preset ecoindex`
// copies it next to the Lighthouse CI configuration it writes). It is the configuration the EcoIndex plugin of
// Lighthouse ships for Lighthouse CI (lighthouse-plugin-ecoindex-core, https://github.com/cnumr/lighthouse-plugin-ecoindex):
// a desktop browser of 1920 x 1080 without throttling, the plugin and its gatherers, which scroll the page to the
// bottom and count the DOM elements, the requests and the transferred bytes the EcoIndex is computed from.
//
// Two settings are changed, so the figures are those of a first visit and do not depend on the screen:
// - the storage is reset before every run, as in the performance measure: each run downloads the page and its
//   assets again instead of reading them from the cache of the previous run (the plugin keeps the storage);
// - the device pixel ratio is 1, the one of the EcoIndex protocol, so the images chosen from a srcset are those
//   of a standard screen.
//
// The plugin is imported from the directory this file is copied to: install it there with Lighthouse CI.
import config from 'lighthouse-plugin-ecoindex-core/helpers/custom-config';

export default {
  ...config,
  settings: {
    ...config.settings,
    disableStorageReset: false,
    screenEmulation: { ...config.settings.screenEmulation, deviceScaleFactor: 1 },
  },
};
