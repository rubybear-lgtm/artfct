// Writes the renderer's seccomp profile for Kubernetes from Docker's.
//
// Docker's format has rules that apply only with a capability or on one kind of
// machine. Kubernetes ignores those conditions and would allow the calls to
// everyone, so they are settled here: no capabilities, amd64 or arm64.
//
//   node scripts/self-hosted/kubernetes-seccomp.mjs          write it
//   node scripts/self-hosted/kubernetes-seccomp.mjs --check  fail if it is stale
import { readFileSync, writeFileSync } from 'node:fs';

const root = new URL('../../', import.meta.url);
const target = new URL('charts/artfct/files/renderer-seccomp.json', root);
const docker = JSON.parse(
    readFileSync(new URL('scripts/renderer/seccomp.json', root), 'utf8'),
);

const machines = ['amd64', 'arm64'];
const syscalls = docker.syscalls
    .filter(
        ({ includes }) =>
            !includes.caps &&
            (!includes.arches ||
                includes.arches.some((arch) => machines.includes(arch))),
    )
    .map(({ names, action, args }) => ({
        names,
        action,
        ...(args?.length && { args }),
    }));
const profile = `${JSON.stringify(
    {
        defaultAction: docker.defaultAction,
        defaultErrnoRet: 1,
        architectures: [
            'SCMP_ARCH_X86_64',
            'SCMP_ARCH_X86',
            'SCMP_ARCH_X32',
            'SCMP_ARCH_AARCH64',
            'SCMP_ARCH_ARM',
        ],
        syscalls,
    },
    null,
    2,
)}\n`;

if (!process.argv.includes('--check')) {
    writeFileSync(target, profile);
} else if (readFileSync(target, 'utf8') !== profile) {
    console.error('Run node scripts/self-hosted/kubernetes-seccomp.mjs');
    process.exit(1);
}
