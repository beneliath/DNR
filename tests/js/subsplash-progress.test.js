const test = require('node:test');
const assert = require('node:assert/strict');
const {createEstimator} = require('../../src/assets/js/audience-subsplash.js');
const progress = (done, overrides = {}) => ({generation:'run-one', phase:'profiles', downloading:true, done, total:100, ...overrides});

test('estimates from observed progress, without inventing an initial rate', () => {
  const estimate = createEstimator();
  assert.match(estimate(progress(20), 0), /Estimating/);
  assert.match(estimate(progress(25), 5000), /Estimating/);
  assert.equal(estimate(progress(30), 10000), 'About 2 minutes remaining in this step.');
  assert.match(estimate(progress(50), 20000), /less than a minute/);
});
test('does not keep counting down when progress stalls', () => {
  const estimate = createEstimator();
  estimate(progress(20), 0);
  estimate(progress(30), 10000);
  assert.match(estimate(progress(30), 45000), /Waiting for more records/);
  assert.match(estimate(progress(40), 50000), /remaining in this step/);
});
test('resets estimates when a run, stage, total, or counter changes', () => {
  for (const change of [{generation:'run-two'}, {phase:'donations'}, {total:120}, {done:5}]) {
    const estimate = createEstimator();
    estimate(progress(20), 0); estimate(progress(30), 10000);
    assert.match(estimate(progress(40, change), 20000), /Estimating/);
  }
});
test('unknown totals, completed downloads and publishing have honest status', () => {
  const estimate = createEstimator();
  assert.match(estimate(progress(20, {total:null}), 0), /Waiting for the download total/);
  assert.match(estimate(progress(100), 10000), /Download complete/);
  assert.equal(estimate(progress(0, {phase:'publish', downloading:false}), 20000), 'Finishing validation and saving.');
});
