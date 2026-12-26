const test = require('node:test');
const assert = require('node:assert/strict');
const IM = require('../../orkui/template/revised-frontend/script/tournament-ironman.js');

// A fight: [ring, winner, loser?] in order (a loser only as an older version stored it).
const fights = (list) => list.map(([ring, w, l], i) => ({
  MatchId: 100 + i, Order: i + 1, RingNumber: ring, Participant1Id: w, Participant2Id: l || 0, Result: '1-wins', Voided: 0,
}));

test('a lost-reply retry reuses its ActionId only while the ring is unchanged (IM2)', () => {
  const now = 1_000_000;
  const pend = { last: 1, lastId: 101, t: now - 5000 };
  assert.equal(IM.retryStillValid(pend, [1, 101], now), true, 'ring as it was: same fight, retried');
  assert.equal(IM.retryStillValid(pend, [2, 102], now), false, 'the fight landed (or another one did): a tap is a new fight');
  assert.equal(IM.retryStillValid(pend, [0, 0], now), false, 'the ring was undone meanwhile');
  assert.equal(IM.retryStillValid(pend, [1, 101], now + IM.RETRY_MS), false, 'too old');
  assert.equal(IM.retryStillValid(null, [1, 101], now), false);
});

test('ringLastFight reads the ring as the screen shows it, including a row added before the refetch', () => {
  const m = fights([[1, 1], [2, 3], [1, 1]]);
  m.push({ MatchId: 'local-4', _fightId: 999, Order: 4, RingNumber: 2, Participant1Id: 3, Result: '1-wins', Voided: 0 });
  assert.deepEqual(IM.ringLastFight(m, 1), [3, 102]);
  assert.deepEqual(IM.ringLastFight(m, 2), [4, 999]);
  assert.deepEqual(IM.ringLastFight(m, 3), [0, 0]);
});

test('replay: holders, wins and streaks match the server rules', () => {
  const r = IM.replay(fights([[1, 1], [1, 1], [1, 2], [2, 1], [2, 1]]));
  assert.deepEqual(r.kings, { 1: 2, 2: 1 });
  assert.equal(r.wins[1], 4);
  assert.equal(r.maxStreak[1], 2, 'dethroned between the two runs');
  assert.equal(r.streak[1], 2);
  assert.equal(r.streak[2], 1);
});

test('replay: a loser stored by an older version is ignored (losses are not tracked)', () => {
  // 3 holds ring 2 (streak 2); an old row names 3 as the loser of a ring-1 fight it was not in.
  const r = IM.replay(fights([[2, 3], [2, 3], [1, 1, 3]]));
  assert.equal(r.streak[3], 2, 'only a beaten holder loses the current streak');
  assert.deepEqual(r.kings, { 1: 1, 2: 3 });
});

test('replay: a withdrawn holder leaves the ring; the current streak ends, the best stays', () => {
  const m = fights([[1, 1], [1, 1], [2, 2]]);
  const out = [{ ParticipantId: 1, Out: 1, AfterId: 102 }];
  const r = IM.replay(m, out);
  assert.deepEqual(r.kings, { 2: 2 }, 'ring 1 is empty');
  assert.equal(r.streak[1], 0, 'withdrawing ends the current streak');
  assert.equal(r.maxStreak[1], 2, 'the best streak stays');
  // Back in line, they win ring 2: not blocked; a new streak starts.
  const r2 = IM.replay(fights([[1, 1], [1, 1], [2, 2], [2, 1], [1, 3]]), out.concat([{ ParticipantId: 1, Out: 0, AfterId: 102 }]));
  assert.deepEqual(r2.kings, { 1: 3, 2: 1 });
  assert.equal(r2.streak[1], 1);
  assert.equal(r2.maxStreak[1], 2);
});

test('replay: back Active, a fighter never gets the ring back, even with nothing fought there', () => {
  const log = [{ ParticipantId: 1, Out: 1, AfterId: 101 }, { ParticipantId: 1, Out: 0, AfterId: 101 }];
  const r = IM.replay(fights([[1, 1], [1, 1]]), log);
  assert.deepEqual(r.kings, {});
  assert.equal(r.streak[1], 0);
});

test('replay: a withdrawal survives an undo of the fight before it', () => {
  // 1 won 100 and 101 on ring 1, withdrew after 101; 101 was undone; 2 then won ring 1 (a new id).
  const m = fights([[1, 1]]).concat([{ MatchId: 105, Order: 2, RingNumber: 1, Participant1Id: 2, Result: '1-wins', Voided: 0 }]);
  const r = IM.replay(m, [{ ParticipantId: 1, Out: 1, AfterId: 101 }]);
  assert.deepEqual(r.kings, { 1: 2 });
  assert.equal(r.streak[1], 0);
  assert.equal(r.maxStreak[1], 1);
});

test('replay: a fight won by a fighter who was out at that point counts, and the ring stays open', () => {
  // 2 took ring 1, withdrew; fight 102 was then changed to 2 (Change winner).
  const m = fights([[1, 1], [1, 2], [1, 2]]);
  const r = IM.replay(m, [{ ParticipantId: 2, Out: 1, AfterId: 101 }]);
  assert.equal(r.wins[2], 2);
  assert.equal(r.maxStreak[2], 1, 'the withdrawal ended the first run');
  assert.equal(r.streak[2], 0);
  assert.deepEqual(r.kings, {}, 'nobody holds ring 1');
});

test('the pad has no line, queue or challenger to suggest', () => {
  assert.equal(IM.queue, undefined);
  assert.equal(IM.lineup, undefined);
});

// ── The pad: one tap (or number + Enter) records; saves queue per ring ──────

const deferred = () => {
  let resolve, reject;
  const p = new Promise((res, rej) => { resolve = res; reject = rej; });
  return { p, resolve, reject };
};
const tick = () => new Promise((r) => setImmediate(r));

test('rapid taps on one ring are all accepted at once and saved one after another, in order', async () => {
  const pad = IM.createPad();
  const sent = [];
  const replies = [];
  const send = (pid) => () => { const d = deferred(); sent.push(pid); replies.push(d); return d.p; };
  const done = [];
  const a = pad.record({ key: '7_1', send: send(1), onDone: (d) => done.push(d.WinnerId) });
  const b = pad.record({ key: '7_1', send: send(2), onDone: (d) => done.push(d.WinnerId) });
  const c = pad.record({ key: '7_1', send: send(2), onDone: (d) => done.push(d.WinnerId) });
  await tick();
  assert.deepEqual(sent, [1], 'the second waits for the first reply (it must carry the ring as the first left it)');
  replies[0].resolve({ status: 0, WinnerId: 1 });
  await tick();
  assert.deepEqual(sent, [1, 2]);
  replies[1].resolve({ status: 0, WinnerId: 2 });
  await tick();
  replies[2].resolve({ status: 0, WinnerId: 2 });
  assert.deepEqual(await Promise.all([a, b, c]), ['ok', 'ok', 'ok']);
  assert.deepEqual(done, [1, 2, 2]);
});

test('another ring never waits for this one', async () => {
  const pad = IM.createPad();
  const sent = [];
  pad.record({ key: '7_1', send: () => { sent.push('r1'); return new Promise(() => {}); } });
  pad.record({ key: '7_2', send: () => { sent.push('r2'); return Promise.resolve({ status: 0 }); } });
  await tick();
  assert.deepEqual(sent, ['r1', 'r2']);
});

test('after a lost reply the next save on that ring reloads the ring first, then sends', async () => {
  const pad = IM.createPad();
  const order = [];
  const lost = [];
  const a = pad.record({ key: '7_1', send: () => { order.push('send1'); return Promise.reject(new Error('timeout')); }, onLost: () => lost.push(1) });
  const b = pad.record({ key: '7_1', send: () => { order.push('send2'); return Promise.resolve({ status: 0 }); }, reload: () => { order.push('reload'); return Promise.resolve(); } });
  assert.deepEqual(await Promise.all([a, b]), ['lost', 'ok']);
  assert.deepEqual(order, ['send1', 'reload', 'send2']);
  assert.deepEqual(lost, [1]);
  // A reload that fails too still lets the save go (the server refuses it if the ring moved on).
  const c = pad.record({ key: '7_1', send: () => Promise.reject(new Error('x')) });
  const d = pad.record({ key: '7_1', send: () => Promise.resolve({ status: 0 }), reload: () => Promise.reject(new Error('offline')) });
  assert.deepEqual(await Promise.all([c, d]), ['lost', 'ok']);
});

test('a refused save (stale, clock locked) does not stop the next tap', async () => {
  const pad = IM.createPad();
  const got = [];
  const a = pad.record({ key: '7_1', send: () => Promise.resolve({ status: 1, error: 'The timer is paused.' }), onDone: (d) => got.push(d.status) });
  const b = pad.record({ key: '7_1', send: () => Promise.resolve({ status: 0 }), onDone: (d) => got.push(d.status) });
  assert.deepEqual(await Promise.all([a, b]), ['refused', 'ok']);
  assert.deepEqual(got, [1, 0]);
});

test('a handler that throws never jams the ring', async () => {
  const pad = IM.createPad();
  const a = pad.record({ key: '7_1', send: () => Promise.resolve({ status: 0 }), onDone: () => { throw new Error('paint failed'); } });
  const b = pad.record({ key: '7_1', send: () => Promise.resolve({ status: 0 }) });
  assert.deepEqual(await Promise.all([a, b]), ['ok', 'ok']);
});

test('a finger bounce on the same tile is one tap; a different tile or a later tap is not', () => {
  const pad = IM.createPad();
  assert.ok(IM.BOUNCE_MS <= 300);
  assert.equal(pad.bounce('7_1', 3, 1000), false);
  assert.equal(pad.bounce('7_1', 3, 1100), true, 'same tile 100 ms later: a bounce');
  assert.equal(pad.bounce('7_1', 4, 1150), false, 'another tile');
  assert.equal(pad.bounce('7_2', 4, 1160), false, 'another ring');
});

test('an ignored bounce does not stretch the window; taps 500 ms apart are all fights', () => {
  const pad = IM.createPad();
  assert.equal(pad.bounce('7_1', 3, 1000), false);
  assert.equal(pad.bounce('7_1', 3, 1000 + IM.BOUNCE_MS - 50), true, 'bounce');
  assert.equal(pad.bounce('7_1', 3, 1000 + IM.BOUNCE_MS + 10), false, 'measured from the last tap that counted');
  const q = IM.createPad();
  assert.deepEqual([q.bounce('7_1', 3, 0), q.bounce('7_1', 3, 500), q.bounce('7_1', 3, 1000)], [false, false, false]);
});

test('a lost save that landed is recognised: the ring moved on by exactly that winner', () => {
  const pend = { winnerId: 1, last: 2, lastId: 101 };
  const before = fights([[1, 1], [1, 1]]);              // ids 100, 101 (the pending save saw 101)
  const landed = before.concat([{ MatchId: 150, Order: 3, RingNumber: 1, Participant1Id: 1, Result: '1-wins', Voided: 0 }]);
  assert.equal(IM.retryLanded(pend, landed, 1), true, 'its winner won the one newer fight: the same save');
  assert.equal(IM.retryLanded(pend, before, 1), false, 'nothing newer: not landed (the plain retry rule applies)');
  const other = before.concat([{ MatchId: 150, Order: 3, RingNumber: 1, Participant1Id: 2, Result: '1-wins', Voided: 0 }]);
  assert.equal(IM.retryLanded(pend, other, 1), false, 'someone else won it: another scorer');
  const two = landed.concat([{ MatchId: 151, Order: 4, RingNumber: 1, Participant1Id: 1, Result: '1-wins', Voided: 0 }]);
  assert.equal(IM.retryLanded(pend, two, 1), false, 'two newer fights: not just this save');
  const ring2 = before.concat([{ MatchId: 150, Order: 3, RingNumber: 2, Participant1Id: 1, Result: '1-wins', Voided: 0 }]);
  assert.equal(IM.retryLanded(pend, ring2, 1), false, 'another ring');
});

test('replay: a fighter out before the log begins never holds a ring', () => {
  // 4 was withdrawn before the start (nothing logged); fight 100 was changed to 4.
  const m = fights([[1, 4], [2, 2]]);
  const r = IM.replay(m, [], [4]);
  assert.deepEqual(r.kings, { 2: 2 });
  assert.equal(r.wins[4], 1);
  assert.equal(r.streak[4], 0);
  // Back Active later (logged): out before that return, so still no ring from fight 100.
  const r2 = IM.replay(m, [{ ParticipantId: 4, Out: 0, AfterId: 101 }], []);
  assert.deepEqual(r2.kings, { 2: 2 });
  // Out now but logged as leaving after fight 100: they held ring 1 until then.
  const r3 = IM.replay(m, [{ ParticipantId: 4, Out: 1, AfterId: 100 }], [4]);
  assert.equal(r3.maxStreak[4], 1);
  assert.deepEqual(r3.kings, { 2: 2 });
});

test('typed numbers: the fighter, or why not', () => {
  const ctx = {
    ring: 1,
    numbers: { 1: 11, 2: 12, 12: 22 },
    statusOf: (pid) => (pid === 12 ? 'withdrawn' : ''),
    ringHeldBy: (pid) => (pid === 22 ? 2 : 0),
  };
  assert.deepEqual(IM.typedWinner('1', ctx), { num: 1, pid: 11 });
  assert.deepEqual(IM.typedWinner(' 1 ', ctx), { num: 1, pid: 11 });
  assert.match(IM.typedWinner('', ctx).err, /Type the winner/);
  assert.match(IM.typedWinner('7', ctx).err, /No fighter #7/);
  assert.match(IM.typedWinner('1a', ctx).err, /not a fighter number/);
  assert.match(IM.typedWinner('2', ctx).err, /withdrawn/);
  assert.match(IM.typedWinner('12', ctx).err, /King of Ring 2/);
  assert.deepEqual(IM.typedWinner('12', Object.assign({}, ctx, { ring: 2 })), { num: 12, pid: 22 }, 'the holder of this ring');
});
