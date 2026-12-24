// Reads container output on stdin: every audit event must be one line of JSON.
let output = '';

for await (const chunk of process.stdin) {
    output += chunk;
}

const events = output
    .split('\n')
    .filter((line) => line.startsWith('{"') && line.includes('"event":'))
    .map((line) => JSON.parse(line));
const names = [...new Set(events.map((event) => event.event))];
const viewed = events.filter((event) => event.event === 'artifact.viewed');
let failed = false;

function check(name, passed) {
    console.log(
        `${passed ? 'ok  ' : 'FAIL'} ${name}${passed ? '' : ` (events: ${names.join(', ') || 'none'})`}`,
    );
    failed ||= !passed;
}

check(
    `audit events are JSON lines on standard output: ${names.join(', ')}`,
    names.length > 0,
);
check(
    'the engine reports who read which artifact',
    viewed.some(
        (event) =>
            event.actor &&
            event.artifact_id &&
            event.org_id &&
            event.timestamp &&
            event.ip,
    ),
);
check(
    'the app reports its own events',
    names.some((name) => !name.startsWith('artifact')),
);
// The test browser shares the proxy's network, so the proxy sees loopback.
check(
    'the engine names the reader, not the proxy',
    viewed.some((event) => ['127.0.0.1', '::1'].includes(event.ip)),
);
check(
    'no event repeats an address the caller wrote',
    !events.some((event) => event.ip === '203.0.113.77'),
);
process.exit(failed ? 1 : 0);
