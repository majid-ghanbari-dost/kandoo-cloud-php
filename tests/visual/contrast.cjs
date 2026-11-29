'use strict';
// WCAG relative luminance, from actual computed CSS on CI synthetic HTTP pages.
// Only opaque colors and transparent ancestor backgrounds are accepted: no approximation of alpha overlays.
exports.assertContrast = async function (page, selectors, minimum = 4.5) {
  for (const selector of selectors) {
    const result = await page.locator(selector).first().evaluate(el => {
      function color(s) {
        const m = s.match(/^rgba?\(\s*(\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\s*\)$/);
        if (!m) throw new Error('Unsupported computed color: ' + s);
        return [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : +m[4]];
      }
      const fg = color(getComputedStyle(el).color);
      if (fg[3] !== 1) throw new Error('Non-opaque foreground');
      let bg;
      for (let node = el; node; node = node.parentElement) {
        const c = color(getComputedStyle(node).backgroundColor);
        if (c[3] === 1) { bg = c; break; }
        if (c[3] !== 0) throw new Error('Partially transparent background');
      }
      if (!bg) bg = [255, 255, 255, 1]; // browser's default canvas
      function luminance(c) {
        const linear = c.slice(0,3).map(v => { v /= 255; return v <= .04045 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4; });
        return .2126 * linear[0] + .7152 * linear[1] + .0722 * linear[2];
      }
      const a = luminance(fg), b = luminance(bg);
      return { foreground:fg.slice(0,3), background:bg.slice(0,3), ratio:(Math.max(a,b)+.05)/(Math.min(a,b)+.05) };
    });
    if (result.ratio < minimum) throw new Error(`Contrast ${selector}: ${result.ratio.toFixed(2)} < ${minimum}, fg=${result.foreground}, bg=${result.background}`);
    console.log(`Contrast ${selector}: ${result.ratio.toFixed(2)}:1`);
  }
};
