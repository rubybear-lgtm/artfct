# Self-hosted Artfct

This guide is for the person who installs Artfct Enterprise in their own
network. Artfct runs from three images, and nothing in it needs the internet.

| Image | What it runs |
|---|---|
| `artfct-web` | The app, the hosted MCP server, the queue worker, the scheduler and the front door |
| `artfct-engine` | The service that stores and serves artifacts |
| `artfct-renderer` | A sealed Chromium that reads artifacts so search can find their text |

You bring PostgreSQL 17 with `pgvector`, and a bucket on S3, Azure Blob
Storage, Google Cloud Storage or an S3-compatible server such as MinIO.

The chart installs Polis (`boxyhq/jackson`) by default. Local sign-in uses it
for SAML, OpenID Connect, invitations and SCIM. Passwords alone let the first
admin sign in but provide no way to add people. Set `polis.enabled: false`
only if you use WorkOS or configure a separate Polis instance.

## Try it on one machine

You need Docker.

```sh
scripts/self-hosted-local.sh up
```

It prints the address and the setup token. Browsers open `*.localhost` names on
your own machine, so there is nothing to add to the hosts file. The stack signs
its own certificate, so the browser warns once for each host. The data is
throwaway, and `scripts/self-hosted-local.sh down` removes it.

This stack is for evaluation. It includes a test identity provider and a license
key that only it accepts.

## Choose two domains

Use one domain for the app and a different registrable domain for artifacts:

| Setting | Example |
|---|---|
| `appHost` | `artfct.company.com` |
| `artifactDomain` | `company-artifacts.com`, so an artifact opens on `team--id.company-artifacts.com` |

Artifacts are pages that people and AI tools wrote, and they can run scripts.
If they shared `company.com`, the browser would send them any cookie your
company sets for that whole domain. `artifacts.company.com` is not a separate
domain for this purpose.

The certificate must cover `appHost`, `*.artifactDomain` and the Polis host.

With two domains, the app's viewer opens a private artifact with a
`SameSite=None; Partitioned` cookie. This is tested in Chromium. It has not been
tested in Safari, or in browsers too old for partitioned cookies. There, an
artifact that loads separate script or style files may open without them.

## Choose who can reach it

The front door is Caddy, configured by `scripts/self-hosted/Caddyfile`. The
chart uses the same file.

| Layout | Settings | Who gets in |
|---|---|---|
| Internal only | Keep `proxy.allowedRanges` at `private_ranges` | Private addresses. Everyone else is disconnected |
| Internet with SSO | `proxy.allowedRanges: 0.0.0.0/0 ::/0` | Everyone reaches sign-in. Artifacts shared with the team need an account |
| Split | The internal settings, plus `dmz.enabled: true` | Inside, everything. From the internet, public artifacts only |

**Internal only.** Also stop public sharing. Regulated Mode always refuses it,
and without Regulated Mode an admin can turn it off in the organization's
settings.

**Internet with SSO.** Put your WAF in front. To let AI tools connect only from
some networks, set `proxy.mcpRanges`. People can still sign in from anywhere,
and `/mcp` answers 403 to other addresses.

**Split.** Point public DNS at the `dmz` service and internal DNS at `proxy`,
under the same names. The internet side uses `Caddyfile.dmz`, which refuses
sign-in, settings, MCP, the API and every route that is not on its list.
It also ignores links, cookies and tokens issued inside, so a signed link to a
team artifact does not open from the internet.

### Load balancers and Ingress controllers

Address ranges work only if the front door sees the caller's own address.

- A load balancer that keeps the address needs nothing. The chart sets
  `externalTrafficPolicy: Local` for this.
- Anything that replaces the address must send `X-Forwarded-For`, and you must
  list its ranges in `proxy.trustedProxies`. The front door ignores the header
  from anyone else, so a caller cannot write its own.

The chart refuses to install when an Ingress or
`externalTrafficPolicy: Cluster` hides the address and `trustedProxies` is
empty. It cannot see a gateway that you manage outside the chart, so check that
one yourself.

## Install on Kubernetes

1. Copy the example closest to your cluster from `charts/artfct/examples/`:
   `eks.yaml`, `aks.yaml`, `gke.yaml` or `on-prem.yaml`, which also covers
   OpenShift. Each one uses the cloud's workload identity for storage, so no
   storage key is stored. `values.yaml` describes every setting.
   In the cloud examples, replace `192.0.2.10/32` in `networkPolicy.polisEgress`
   with the IP ranges for your identity provider's HTTPS endpoints. Polis needs
   port 443 for SAML metadata URLs, OpenID Connect discovery and code exchange.
   Keep the PostgreSQL rule on port 5432.
2. Create the Secrets below and the TLS Secret.
3. Put the renderer's seccomp profile on each node, as described under
   [Renderer](#renderer).
4. Install the chart:

   ```sh
   helm upgrade --install artfct charts/artfct -n artfct -f values.yaml --wait --wait-for-jobs
   ```

5. Open `https://<appHost>/setup`, enter `ARTFCT_SETUP_TOKEN` and create the
   first admin. Setup closes after that.

Upgrade with the same command and new image tags. The app waits for database
migrations before starting. Helm waits for the setup job to finish both the
migrations and publication of the app's signing keys to the engine.

The network policies need a network plugin that enforces them. Without one, the
renderer can reach your network and the internet.

### Secrets

Each Secret holds environment variables. Generate random values with
`openssl rand -hex 32`, unless the table says otherwise.

| Secret | Variable | Value |
|---|---|---|
| `artfct-shared` | `ARTFCT_ARTIFACT_TOKEN_SECRET` | Random. Signs links to private artifacts |
| | `ARTFCT_JWKS_WRITE_SECRET`, `ARTFCT_REVOCATION_WRITE_SECRET`, `ARTFCT_LIMITS_WRITE_SECRET`, `ARTFCT_GOVERNANCE_SECRET`, `ARTFCT_WORKER_EVENT_SECRET` | Random, each different. The app and engine use them to trust each other |
| `artfct-app` | `APP_KEY` | `base64:` followed by the output of `openssl rand -base64 32` |
| | `DB_PASSWORD` | The database password |
| | `ORG_JWT_PRIVATE_KEY_B64` | An RSA private key of 2048 bits or more, in PEM form and then base64 on one line |
| | `ORG_JWT_KID` | A name for that key, such as `2027-01` |
| | `ARTFCT_VISITOR_KEY_SECRET` | Random, and the same in `artfct-engine` |
| | `ARTFCT_SETUP_TOKEN` | Random. Needed until the first admin exists |
| | `ARTFCT_LICENSE_KEY` | Your license |
| | `POLIS_API_KEY`, `POLIS_CLIENT_SECRET_VERIFIER`, `POLIS_WEBHOOK_SECRET` | Random, if you use Polis |
| `artfct-engine` | `ARTFCT_DATABASE_URL` | `postgres://user:password@host:5432/artfct` |
| | `ARTFCT_VISITOR_KEY_SECRET` | As above |
| | `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | Only for storage without workload identity |
| `artfct-polis` | `DB_URL` | A database of its own, such as `postgres://user:password@host:5432/polis` |
| | `JACKSON_API_KEYS`, `API_KEYS` | The value of `POLIS_API_KEY` |
| | `CLIENT_SECRET_VERIFIER` | The value of `POLIS_CLIENT_SECRET_VERIFIER` |
| | `NEXTAUTH_SECRET` | Random |
| | `DB_ENCRYPTION_KEY` | The output of `openssl rand -hex 16` |
| | `SAML_AUDIENCE` | The entity ID your identity provider should expect |

Mail and indexing settings go in `web.env`, and their passwords in
`artfct-app`. Sign-in, identity providers, search models and lost admin access
are covered in `DOCUMENTATION.md` under "Self-hosted sign-in and adapters".

### Renderer

The renderer opens untrusted pages, so it runs Chromium with its own sandbox and
can reach only the engine. The sandbox needs two things from each node:

- The seccomp profile `charts/artfct/files/renderer-seccomp.json`, copied to
  `/var/lib/kubelet/seccomp/artfct/renderer.json`. The Security Profiles
  Operator can do this for you. Kubernetes ignores parts of Docker's profile
  format, so do not use `scripts/renderer/seccomp.json` here.
- On Ubuntu 24.04, `kernel.apparmor_restrict_unprivileged_userns=0`.

If you cannot do this, turn the sandbox off as `values.yaml` describes, and run
the renderer under gVisor. `examples/gke.yaml` does that.

## Artifact data

An artifact can keep shared data, such as the cards on a board. Its page and
your AI tools read and write that data. This is off until you turn it on.

- **Kubernetes:** set `artifactData: true`.
- **Without the chart:** set `ARTFCT_ARTIFACT_DB_ENABLED=true` on the engine and
  on every app container.

It applies to every organization on the deployment. AI tools list the new
`db_*` tools when they next connect. If one answers `insufficient_scope`, connect
it again and approve reading and changing data. If you turn artifact data off,
the data stays in the database but nobody can read it until you turn it back on.

## Regulated Mode

Set `regulatedMode: true` to do the following:

- refuse public sharing and external origins, including for artifacts that were
  already public
- end idle sessions after 15 minutes, and shorten tokens and links
- write each audit event as one JSON line to the container's standard output,
  where your log collector can pick it up

**Limit.** The app and the engine record addresses differently:

| Events from | Address recorded |
|---|---|
| The engine, such as an artifact being read | The person's address, if `engine.trustedProxies` covers the pod network. Otherwise the front door's |
| The app, such as signing in or changing a member | Always the front door's address |

The app reads no address from a header, on purpose. Both kinds of event name the
person who acted. To match app events to an address, use your load balancer's log.

## Check the images

Each release is signed by its GitHub workflow and carries a CycloneDX list of
its contents:

```sh
cosign verify <registry>/artfct-web:<version> \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com \
  --certificate-identity https://github.com/rubybear-lgtm/artfct/.github/workflows/self-hosted-release.yml@refs/heads/main
```

A release stops if an image has a known critical or high vulnerability.

## For people who work on Artfct

`scripts/self-hosted-local.sh` with no argument lists the checks. `airgap` runs
all the product checks on networks with no route to the internet, and CI runs
the same command.
