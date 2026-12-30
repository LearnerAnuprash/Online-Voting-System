# Matdan: online voting portal on WordPress

Voters register with a National ID (NID), a document photo and a live face check. An officer approves
them. Each approved voter can vote once per election with a sealed ballot. English and Nepali.

> **Academic project:** built for the E-Governance practical of BSc CSIT, 6th semester. It is not
> affiliated with the Government of Nepal or the Election Commission.

![Home page of the Matdan online voting portal](docs/screenshots/home.png)

![Elections page showing an open demonstration election](docs/screenshots/elections.png)

> **This is a demonstration system until the responsible authority says otherwise.** See
> [Before real use](#before-real-use).

## Start

Needs Docker and OpenSSL.

```bash
bin/setup.sh --demo    # leave out --demo for an empty portal
```

It prints the admin password once. Portal: http://localhost:8090, admin: `/wp-admin`, e-mail inbox for
development: http://localhost:8025. 
Ready-to-vote demo voters: NID `2000000001`, `2000000002`, `2000000003`, password `demo-voter-2026`. Each saves
the first face it sees and stops working when demo mode is off. To test registration instead, use NID
`1000000001`, born `1990-01-15`. Demo counting passphrase: `demo-passphrase-2026`.

To add your own ready-to-vote demo voter (NID of 10 or 11 digits):

```sh
docker compose exec -u www-data web wp matdan demo-voter 90000000001 'Full Name' --email=name@matdan.example --password='...'
```

Browsers only allow the camera on `localhost` or HTTPS.

## Parts

| Path | What it does |
| --- | --- |
| `wp-content/plugins/matdan` | All voting logic, REST API, admin screens, shortcodes, `wp matdan` commands |
| `wp-content/themes/matdan-portal` | Look and layout only; can be replaced |
| `services/face` | Internal, stateless service that measures faces. Not reachable from outside |
| `tests` | End-to-end test on a disposable stack |

Every screen is a shortcode, so another theme can use them: `[matdan_register]`, `[matdan_login]`,
`[matdan_dashboard]`, `[matdan_elections]`, `[matdan_vote]`, `[matdan_results]`, `[matdan_verify]`.
Colours are CSS variables in `assets/app.css`. Authority and portal names are in Settings.

## How it works

1. **Register:** NID and birth date are checked against the voter roll, then e-mail code, document, face check.
2. **Approve:** an officer compares the document, live photo and roll entry, then approves or rejects with a
   reason. Rejected voters can submit again.
3. **Sign in:** NID and password, e-mail code, face match.
4. **Vote:** needs a face match from the last 10 minutes. The voter gets a receipt.
5. **Count:** after closing, an election officer enters the passphrase, checks the totals and releases them.

| Rule | How it is enforced |
| --- | --- |
| One vote each | Primary key on (election, voter), written in the same transaction as the ballot |
| Secret ballot | The ballot row has no voter, time or sequence, and is encrypted to the election key |
| No early results | The key is locked by a passphrase that is never stored |
| No altered or missing ballots | Counting stops if a ballot was changed or ballots and voters differ |
| Face check on the server | Random movements; the browser never supplies a score or face data |
| Private documents | Re-encoded, encrypted, outside the web root, shown only to reviewers |
| Accountable staff | Separate Verification Officer and Election Officer roles, hash-chained audit log |

## Voter roll and the national registry

Import a CSV under **Matdan > Voter roll** (`nid,dob,full_name,constituency`, AD dates) or run
`wp matdan import file.csv`. When official registry access exists, implement `Matdan\RegistrySource`
and return it from the `matdan_registry` filter. Nothing else changes.

## Scaling

- The web and face containers keep no state of their own. Run several behind a load balancer, with the
  private document folder on shared storage. Set the balancer's IP under Settings > Trusted proxy.
- Face checks use the most CPU, about 0.4 s per frame per core. Scale that service first.
- Large counts: `docker compose exec -u www-data web wp matdan count <id>` has no web time limit.
- Run `wp cron event run --due-now` from system cron instead of on page visits.

## Before real use

- Legal authority from the Election Commission, and permission for the state name and emblem.
- An independent security audit and a load test. Neither has been done.
- Official NID registry access. Without it, the imported voter roll is the only identity source.
- Certified liveness detection. The built-in check stops photos and swapped faces, but a deepfake or a
  replayed video through a virtual camera could pass. Test accuracy on Nepali faces too.
- HTTPS, a real mail server, and two-factor sign-in for staff accounts.
- Split the counting passphrase between several trustees, and back up `MATDAN_KEY` away from the database.
- Someone who controls the running server could still watch votes as they are cast, and nobody can
  prevent pressure on a voter at home. These are limits of online voting itself.

## Test

`FIXTURES=/path/to/photos tests/run.sh` (the needed photos are listed in the script).
