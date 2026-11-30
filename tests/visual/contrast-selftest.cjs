'use strict';
// Synthetic unit checks for the contrast gate, including failure cases.
const assert = require('node:assert/strict');
const { assertContrast } = require('./contrast.cjs');
module.exports = async function testContrastGate() {
  const previous = global.getComputedStyle;
  global.getComputedStyle = node => node.style;
  const fixture = (fg, bg, parent = null) => ({
    style:{ color:fg, backgroundColor:bg }, parentElement:parent
  });
  const page = node => ({ locator:() => ({first:() => ({ evaluate:fn => Promise.resolve(fn(node)) })}) });
  try {
    const white = fixture('rgb(0, 0, 0)', 'rgb(255, 255, 255)');
    await assertContrast(page(white), ['TEST black-on-white'], 21);
    await assert.rejects(assertContrast(page(white), ['TEST threshold'], 21.01), /< 21\.01/);
    const invisible = fixture('rgb(255, 255, 255)', 'rgb(255, 255, 255)');
    await assert.rejects(assertContrast(page(invisible), ['TEST invisible']), /1\.00 < 4\.5/);
    const child = fixture('rgb(0, 0, 0)', 'rgba(0, 0, 0, 0)', white);
    await assertContrast(page(child), ['TEST inherited opaque background'], 21);
    const partial = fixture('rgb(0, 0, 0)', 'rgba(255, 255, 255, 0.5)');
    await assert.rejects(assertContrast(page(partial), ['TEST unsupported alpha']), /Partially transparent/);
  } finally {
    if (previous === undefined) delete global.getComputedStyle; else global.getComputedStyle = previous;
  }
  console.log('Synthetic contrast gate self-test passed.');
};
