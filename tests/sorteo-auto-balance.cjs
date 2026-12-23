const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('src/pages/SorteoLegacyPageIsland.jsx', 'utf8');
const context = vm.createContext({
  FOOTBALL_BALANCE_MARGIN: 1,
  drawSignature: teams => JSON.stringify(teams),
  selectTopDraw: pool => pool[0],
  isBetterDraw: (a, b) => a.rank < b.rank,
});
vm.runInContext(source.slice(source.indexOf('function collectTopDraw('), source.indexOf('async function refineDrawFormations(')), context);
const candidate = (diff, id, valid = true) => ({ teams:[[id]], evaluation:{ diff, valid, rank:id } });
const select = (pool, avoid = new Set()) => context.selectAutomaticBalanceDraw(pool, avoid);
assert.equal(select([candidate(0,1),candidate(0.05,2)]).usedMaxDiff, 1);
assert.equal(select([candidate(0.31,1),candidate(0.04,2)]).usedMaxDiff, 1);
assert.equal(select([candidate(0.1,1)]).usedMaxDiff, 1);
assert.equal(select([candidate(0.10000000001,1)]).usedMaxDiff, 1);
assert.equal(select([candidate(0.11,1)]).usedMaxDiff, 1);
assert.equal(select([candidate(0,1,false),candidate(0.21,2)]).usedMaxDiff, 1);
assert.equal(select([candidate(0,1)], new Set(['[[1]]'])), null);
assert.equal(select([]), null);
assert.equal(select([candidate(1.21,1),candidate(1.34,2)]).usedMaxDiff, 1.3);
let pool = [];
for (let id = 0; id < 100; id++) pool = context.collectTopDraw(pool, candidate((100-id)/10, id), null, { autoBalance:true });
assert(pool.some(item => item.evaluation.diff === 0.1), 'Retain tight candidates even when other scoring criteria rank them lower');
assert(pool.length <= 64);
console.log('OK automatic thresholds, rounding, invalid/excluded draws and candidate retention');

const footballContext = vm.createContext({ FOOTBALL_BALANCE_MARGIN: 1, REQUIRED_FIELD_LINES: ['DEF','MED','DEL'] });
vm.runInContext(source.slice(source.indexOf('function isBetterDraw('), source.indexOf('function drawsAreNear(')), footballContext);
const better = footballContext.isBetterDraw;
const score = { teamMetrics: [], hardViolations: 0, diff: 0.1, paceExcess: 0,
  lineQualityCost: 30, enduranceGap: 0.5, recorridoDistributionScore: 0.1, mobilityGap: 0,
  mobilitySectorCost: 0, verySlowSpread: 0, profileCost: 0, shapePenalty: 0,
  adaptationCount: 0, potCompensationCost: 0, potExchangePenalty: 0, secondaryCost: 0 };
assert.equal(better({...score, diff: 0.5, lineQualityCost: 5}, score), true, 'Better lines can justify a small total gap');
assert.equal(better({...score, diff: 1.1, lineQualityCost: 0}, score), false, 'Stay within one point when feasible');
assert.equal(better({...score, hardViolations: 1, lineQualityCost: 0}, score), false, 'Mandatory constraints come first');
assert.equal(better({...score, profileCost: 2}, score), false, 'Distribute strong and weak profiles');
assert.equal(better({...score, diff: 0.8, eliteExcess: 0}, {...score, eliteExcess: 1, lineQualityCost: 0}), true, 'Separate the strongest natural-line players within the margin');
assert.equal(better({...score, diff: 1.1, eliteExcess: 0}, {...score, eliteExcess: 1}), false, 'Respect the agreed point margin');
assert.equal(better({...score, lineBalance:{details:{DEF:{gap:1.5}}}}, {...score, lineQualityCost:0, lineBalance:{details:{DEF:{gap:2.5}}}}), true, 'Avoid an excessive strength gap within the same field line');
assert.equal(better({...score, historyPenalty: 0}, {...score, historyPenalty: 100}), false, 'History alone cannot rank arbitrary teams');
console.log('OK football margin, profiles and mandatory constraints');
const historyContext = vm.createContext({ console });
vm.runInContext(fs.readFileSync('assets/player-rating.js', 'utf8'), historyContext);
historyContext.GoodfellasRating.configure(JSON.parse(fs.readFileSync('assets/player-rating-policy.json', 'utf8')));
vm.runInContext(source.slice(0, source.indexOf('function iconPath('))
  .replace(/^import .*;\r?\n/gm, '').replace(/^export /gm, '')
  .replace(/function TeamRadar\([\s\S]*?(?=const LINE_STRENGTH_BALANCE_WEIGHTS)/, ''), historyContext);
(async () => {
  const result = await vm.runInContext(`(async () => {
    const roles = ['ARQ','DEF','DEF','MED','DEL'];
    const teams = [0,1].map(side => roles.map((role,index) => normalizePlayer({
      id:side*10+index+1, positions:role, puntuacion:4, ritmo_stat:4, resistencia:4, regularidad:3.5
    },index)));
    const assignments = Object.assign({}, ...teams.map(team => buildTeamAssignment(team)));
    const history = {'2-4':5};
    const draw = {teams, assignments, evaluation:scoreTeams(teams,history,assignments), usedMaxDiff:1};
    const improved = await reduceRepeatedTeammates(draw,history,{},new Set(),{maxDiff:1});
    const unequal = teams.map(team => team.map(player => [12,13,14].includes(player.id) ? {...player,ritmo_stat:6} : player));
    const unequalDraw = {...draw,teams:unequal,evaluation:scoreTeams(unequal,history,assignments)};
    const unchanged = await reduceRepeatedTeammates(unequalDraw,history,{},new Set(),{maxDiff:1});
    return {before:draw.evaluation.historyPenalty, after:improved.evaluation.historyPenalty,
      valid:improved.evaluation.valid, worsened:isBetterDraw(draw.evaluation,improved.evaluation),
      blocked:drawSignature(unchanged.teams)===drawSignature(unequal)};
  })()`,historyContext);
  assert.ok(result.after < result.before, 'Equivalent exchanges reduce repeated pairings');
  assert.equal(result.valid,true);
  assert.equal(result.worsened,false);
  assert.equal(result.blocked,true, 'Do not exchange materially different players for history');
  console.log('OK history improves only through equivalent exchanges');
})().catch(error => { console.error(error); process.exitCode = 1; });

const lineDistribution = vm.runInContext(`(() => {
  const roster = Array.from({length:3}, (_, team) => ['ARQ','DEF','DEF','MED','DEL'].map((role,index) => {
    const rating = role === 'DEF' ? [5.7,5.5,5.2,3,3,2.9][team*2+index-1] : 3.5;
    return normalizePlayer({id:team*10+index+1, positions:role, puntuacion:rating, tecnica:rating,
      solidez:rating, ritmo_stat:rating, resistencia:rating, pase_vision:rating, ataque:rating,
      compromiso:rating, mentalidad:rating, regularidad:3.5},index);
  }));
  const concentrated = lineStrengthBalance(roster);
  const distributed = roster.map(team=>team.slice());
  [distributed[0][2],distributed[2][1]] = [distributed[2][1],distributed[0][2]];
  const balanced = lineStrengthBalance(distributed);
  return {before:concentrated.details.DEF.eliteGroups.map(group=>group.excess),
    after:balanced.details.DEF.eliteGroups.map(group=>group.excess),
    counts:balanced.details.DEF.eliteCounts};
})()`,historyContext);
assert.ok(lineDistribution.before.some(excess=>excess>0),'Detect two best defenders on the same team');
assert.ok(lineDistribution.after.every(excess=>excess===0),'Distribute the strongest two and three defenders');
assert.deepEqual(Array.from(lineDistribution.counts),[1,1,1]);
console.log('OK strongest natural-line players distributed');
