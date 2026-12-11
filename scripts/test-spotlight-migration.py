"""Exercise the real CLI and HTTP entry points on an empty, disposable MySQL DB."""

import base64
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
IDS = [4136, 4197, 4291, 4447, 4486, 4548]
SLUGS = [
    "fortnite-infinite-s1",
    "fortnite-vbucks-guide",
    "fortnite-eac-linux-previewrelease",
    "fornite-c8s1",
    "fortnite-c8s1-battle-pass-rewards",
    "fortnite-c8s1-healing-item-changes",
]
TAX = "luna_spotlight"
OLD = "/category/spotlight/fortnite-c8s1/"
NEW = "/spotlight/fortnite-c8s1/"


def install_pinned_mu_engine(site, wp):
    mu = (site / "wp-content/mu-plugins").resolve()
    revision = subprocess.check_output(["git", "-C", ROOT, "rev-parse", "HEAD"], text=True).strip()
    engine = mu / ("luna-engine-" + revision)
    shutil.copytree(ROOT / "plugins-embedded/luminous-core-engine", engine)
    loader = mu / "luminous-core-engine.php"
    shutil.copyfile(ROOT / "scripts/luna-engine-mu-loader.php", loader)
    assert wp("eval", "echo LUMINOUS_CORE_ENGINE_DIR;") != str(engine)

    release = {"sha": revision, "files": {
        item.name: hashlib.sha256(item.read_bytes()).hexdigest()
        for item in engine.iterdir() if item.is_file()
    }}
    config = "json_decode(base64_decode('" + base64.b64encode(
        json.dumps(release).encode()).decode() + "'),true)"
    wp("config", "set", "LUNA_ENGINE_MU_RELEASE", config, "--raw")
    assert wp("eval", "echo LUMINOUS_CORE_ENGINE_DIR;") == str(engine)

    rest = engine / "spotlight-rest.php"
    original = rest.read_bytes()
    rest.write_bytes(original + b"// changed in fixture")
    wp("eval", "echo 1;", error="pinned release file missing or changed")
    rest.write_bytes(original)
    old = mu / "00-legacy-engine.php"
    old.write_text("<?php function luminous_core_engine_init() {}")
    wp("eval", "echo 1;", error="another Engine loaded")
    old.unlink()
    wp("plugin", "activate", "luminous-core-engine")
    assert wp("eval", "echo LUMINOUS_CORE_ENGINE_DIR;") == str(engine)
    wp("plugin", "deactivate", "luminous-core-engine")
    print("Pinned MU loaded; missing configuration, changed REST file and duplicate Engine checked")
    return engine


def rehearse_approval(site, wp, command, check_http, engine):
    """Use ephemeral signing keys on a disposable DB, with the protected gate on."""
    files = site.parent.resolve()
    keys = json.loads(subprocess.check_output(
        ["php", "-r", """
        for ($i = 0; $i < 3; ++$i) {
            $pair = sodium_crypto_sign_keypair();
            $keys[] = [base64_encode(sodium_crypto_sign_publickey($pair)),
                base64_encode(sodium_crypto_sign_secretkey($pair))];
        }
        echo json_encode($keys);
        """], text=True,
    ))

    def sign(path, payload, role):
        # Fixture-only keys enter via stdin and are never part of WP-CLI configuration.
        path.write_text(subprocess.check_output(
            ["php", "-r", """
            [$payload, $key] = json_decode(stream_get_contents(STDIN), true);
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
            echo json_encode(['payload' => base64_encode($body),
                'signature' => base64_encode(sodium_crypto_sign_detached($body, base64_decode($key)))]);
            """],
            input=json.dumps([payload, keys[role][1]]), text=True,
        ))
        return hashlib.sha256(path.read_bytes()).hexdigest()

    def fingerprint():
        return json.loads(command("audit", "--approval-state"))

    before = fingerprint()["state"]
    command("activate")
    active = fingerprint()["state"]
    command("rollback")
    rolled_back = fingerprint()["state"]
    # An older, valid activation may have already stored the legacy path map.
    assert before == rolled_back
    wp("config", "set", "WP_ENVIRONMENT_TYPE", "staging")
    target = fingerprint()["target"]
    release_sha = subprocess.check_output(["git", "-C", ROOT, "rev-parse", "HEAD"], text=True).strip()
    receipt, grant, backup, ledger = (files / name for name in ("receipt", "grant", "backup", "ledger"))
    backup.write_bytes(b"isolated fixture: no site data")
    ledger.touch()
    backup_hash = hashlib.sha256(backup.read_bytes()).hexdigest()
    restored = dict(target, database=target["database"] + "_restored")
    transitions = {
        "stage": (before, before),
        "activate": (before, active),
        "rollback": (active, rolled_back),
    }
    evidence = {
        "format": "luna-spotlight-restore-v1", "result": "passed", "backup_sha256": backup_hash,
        "source_target": target, "restored_target": restored, "release_sha": release_sha,
        "rehearsal": {name: {"before_sha256": old["sha256"], "after_sha256": new["sha256"]}
                      for name, (old, new) in transitions.items()},
    }
    receipt_hash = sign(receipt, evidence, 2)
    policy = {
        "forward_key": keys[0][0], "rollback_key": keys[1][0], "restore_key": keys[2][0],
        "release_sha": release_sha, "backup": str(backup), "receipt": str(receipt), "ledger": str(ledger),
        "target": target, "engine_dir": str(engine),
        "engine_files": {name: hashlib.sha256((engine / name).read_bytes()).hexdigest()
                         for name in ("luminous-core-engine.php", "spotlight.php", "spotlight-rest.php", "spotlight-migration.php",
                                      "spotlight-approval.php")},
    }
    policy_literal = "json_decode(base64_decode('" + base64.b64encode(
        json.dumps(policy).encode()).decode() + "'),true)"
    wp("config", "set", "LUNA_SPOTLIGHT_APPROVAL_POLICY", policy_literal, "--raw")

    def approval(operation, number, role=0, **overrides):
        start, end = transitions[operation]
        now = int(time.time())
        payload = {
            "format": "luna-spotlight-approval-v1", "id": f"{number:032x}", "operation": operation,
            "issued_at": now - 5, "expires_at": now + 600, "target": target, "release_sha": release_sha,
            "features": start["features"], "before_sha256": start["sha256"], "after_sha256": end["sha256"],
            "backup_sha256": backup_hash, "receipt_sha256": receipt_hash,
        }
        payload.update(overrides)
        sign(grant, payload, role)
        return "--approval=" + str(grant)

    command("stage", approval("stage", 16), error="freeze scheduling")
    wp("config", "set", "LUNA_SPOTLIGHT_MIGRATION_FREEZE", "true", "--raw")
    wp("config", "set", "DISABLE_WP_CRON", "false", "--raw")
    command("stage", approval("stage", 17), error="freeze scheduling")
    wp("config", "set", "DISABLE_WP_CRON", "true", "--raw")
    # A protected snapshot must stay stable even if a health check renders the front end.
    check_http(False, IDS)
    assert fingerprint()["state"] == before

    command("stage", approval("stage", 1, expires_at=0), error="expired")
    command("stage", approval("stage", 2, target=dict(target, prefix="wrong_")), error="differs")
    command("stage", approval("stage", 3, release_sha="0" * 40), error="differs")
    command("stage", approval("stage", 4, backup_sha256="0" * 64), error="restoration evidence")
    command("stage", approval("stage", 5, features=[-1]), error="differs")
    command("stage", approval("stage", 6, role=1), error="invalid signature")
    raw_backup = backup.read_bytes()
    backup.write_bytes(b"changed")
    command("stage", approval("stage", 13), error="restoration evidence")
    backup.write_bytes(raw_backup)
    with ledger.open("a") as held:
        fcntl.flock(held, fcntl.LOCK_EX)
        command("stage", approval("stage", 14), error="ledger unavailable or busy")
    assert fingerprint()["state"] == before and ledger.stat().st_size == 0

    wrong_after = "f" * 64
    evidence["rehearsal"]["activate"]["after_sha256"] = wrong_after
    receipt_hash = sign(receipt, evidence, 2)
    command("activate", approval("activate", 15, after_sha256=wrong_after), error="write result differs")
    assert fingerprint()["state"] == before and check_http(False, IDS)
    evidence["rehearsal"]["activate"]["after_sha256"] = active["sha256"]
    receipt_hash = sign(receipt, evidence, 2)

    stage = approval("stage", 7)
    command("stage", stage)
    command("stage", stage, error="already consumed")
    assert fingerprint()["state"] == before
    command("activate", approval("activate", 8))
    assert fingerprint()["state"] == active and check_http(True, IDS)
    activation_id = f"{8:032x}"
    command("rollback", approval("rollback", 9, activation_id=activation_id), error="invalid signature")
    command("rollback", approval("rollback", 10, role=1, activation_id="0" * 32), error="bound activation")
    command("rollback", approval("rollback", 11, role=1, activation_id=activation_id))
    assert fingerprint()["state"] == rolled_back and check_http(False, IDS)
    command("activate", approval("activate", 12))
    assert fingerprint()["state"] == active and check_http(True, IDS)
    assert [json.loads(line)["event"] for line in ledger.read_text().splitlines()] == [
        "begin", "stopped",
    ] + ["begin", "ready", "committed"] * 4
    wp("config", "delete", "LUNA_SPOTLIGHT_APPROVAL_POLICY")
    wp("config", "delete", "LUNA_SPOTLIGHT_MIGRATION_FREEZE")
    wp("config", "set", "WP_ENVIRONMENT_TYPE", "development")
    command("rollback")
    print("Signed protected stage, activation, rollback and retry gates checked")

    witness = ["php", str(ROOT / "scripts/spotlight-witness.php")]
    operator = files / "operator"
    key = subprocess.check_output(witness + ["init", str(operator)], text=True).strip()
    mirror = files / "mirror"
    mirror.touch()
    policy.update(witness_key=key, ledger=str(mirror))
    wp("config", "set", "WP_ENVIRONMENT_TYPE", "staging")
    wp("config", "set", "LUNA_SPOTLIGHT_MIGRATION_FREEZE", "true", "--raw")
    wp("config", "set", "LUNA_SPOTLIGHT_APPROVAL_POLICY",
       "json_decode(base64_decode('" + base64.b64encode(json.dumps(policy).encode()).decode() + "'),true)", "--raw")

    def witnessed(operation, number, fail=False, **options):
        flag = approval(operation, number, witness_key=key, **options)
        result = subprocess.run(witness + ["run", str(operator), str(grant),
            os.getenv("WP_CLI_BIN", "wp"), "--path=" + str(site), "luna", "spotlight", operation, flag],
            text=True, capture_output=True, timeout=45)
        assert bool(result.returncode) == fail, result.stderr
        if not fail:
            assert mirror.read_bytes() == (operator / "events.jsonl").read_bytes()

    witnessed("stage", 20)
    witnessed("stage", 20, fail=True)
    saved = mirror.read_bytes()
    for altered in (b"", saved.splitlines(keepends=True)[0], saved.replace(b"ready", b"bogus")):
        mirror.write_bytes(altered)
        witnessed("activate", 21, fail=True)
        assert fingerprint()["state"] == before
    mirror.write_bytes(saved)
    witnessed("activate", 22)
    assert fingerprint()["state"] == active
    witnessed("rollback", 23, role=1, activation_id=f"{22:032x}")
    assert fingerprint()["state"] == before
    wp("config", "delete", "LUNA_SPOTLIGHT_APPROVAL_POLICY")
    wp("config", "delete", "LUNA_SPOTLIGHT_MIGRATION_FREEZE")
    wp("config", "set", "WP_ENVIRONMENT_TYPE", "development")
    print("External ledger replay, deletion, truncation, tampering and rollback checked")


def rehearse(site, base):
    def wp(*args, error=None):
        cli = [os.getenv("WP_CLI_BIN", "wp"), "--path=" + str(site)]
        result = subprocess.run(cli + list(args), text=True, capture_output=True)
        if error:
            assert result.returncode and error in result.stderr, (
                args[0],
                result.stderr,
            )
        elif result.returncode:
            raise RuntimeError(result.stderr)
        return result.stdout.strip()

    def command(*args, **kwargs):
        return wp("luna", "spotlight", *args, **kwargs)

    def assert_public_change_requires_own_transaction(verb):
        wp(
            "eval",
            r"""
            global $wpdb, $wp_rewrite;
            $verb = '%s';
            $service = new \LuminousCore\Engine\SpotlightMigration();
            $taxonomy = get_taxonomy('luna_spotlight');
            $rules = $wp_rewrite->rules;
            $mode = \LuminousCore\Engine\Spotlight::active();
            $wpdb->query('START TRANSACTION');
            add_option('public_change_outer_marker','sentinel');
            try {
                $service->$verb();
                throw new Exception('Nested public change unexpectedly succeeded.');
            } catch (RuntimeException $error) {
                if (!str_contains($error->getMessage(), 'standalone transaction')) throw $error;
            }
            if (get_option('public_change_outer_marker') !== 'sentinel' ||
                $taxonomy !== get_taxonomy('luna_spotlight') || $rules !== $wp_rewrite->rules ||
                $mode !== \LuminousCore\Engine\Spotlight::active()) {
                throw new Exception('Rejected public change altered the enclosing operation.');
            }
            $wpdb->query('ROLLBACK');
            if ($wpdb->get_var("SELECT option_value FROM {$wpdb->options}
                WHERE option_name = 'public_change_outer_marker'") !== null) {
                throw new Exception('Rejected public change committed the caller marker.');
            }
            """
            % verb,
        )
        print(f"Nested {verb} was rejected without changing the outer transaction or runtime")

    def state():
        return json.loads(
            wp(
                "eval",
                """
            $result=[];
            foreach([4136,4197,4291,4447,4486,4548,4553] as $id){
                $result[]=[$id,get_post_status($id),get_permalink($id),wp_get_post_categories($id),
                    node_get_primary_category($id)->term_id,wp_get_object_terms($id,'luna_spotlight',['fields'=>'ids'])];
            }
            echo wp_json_encode($result);
        """,
            )
        )

    def check_http(active, expected):
        output = subprocess.check_output(
            [
                "curl",
                "-fsSL",
                "-D",
                str(site / "headers"),
                "-w",
                "\n%{http_code} %{num_redirects} %{url_effective}",
                base + OLD,
            ],
            text=True,
        )
        html, summary = output.rsplit("\n", 1)
        assert summary == f"200 {int(active)} {base}{NEW if active else OLD}", summary
        found = sorted(map(int, re.findall(r'<article id="post-(\d+)"', html)))
        assert found == sorted(expected), (found, expected)
        if active:
            assert " 301 " in (site / "headers").read_text()
            assert re.findall(r'<link rel="canonical" href="([^"]+)"', html) == [
                base + NEW
            ]
        return summary

    db = os.environ["SPOTLIGHT_TEST_DB"]
    if not db.startswith("spotlight_cli_test"):
        raise ValueError(
            "Use an empty database named spotlight_cli_test with an optional suffix"
        )
    wp(
        "config",
        "create",
        "--dbname=" + db,
        "--dbuser=" + os.getenv("SPOTLIGHT_TEST_DB_USER", "root"),
        "--dbpass=" + os.environ["SPOTLIGHT_TEST_DB_PASSWORD"],
        "--dbhost=" + os.environ["SPOTLIGHT_TEST_DB_HOST"],
        "--skip-check",
        "--skip-salts",
    )
    if wp("db", "query", "SHOW TABLES", "--skip-column-names"):
        raise ValueError("The test database must be empty")
    wp("config", "set", "WP_ENVIRONMENT_TYPE", "local")
    wp("config", "set", "DISABLE_WP_CRON", "true", "--raw")
    wp("config", "set", "WP_HTTP_BLOCK_EXTERNAL", "true", "--raw")
    wp(
        "core",
        "install",
        "--url=" + base,
        "--title=Review",
        "--admin_user=review",
        "--admin_password=fixture-only",
        "--admin_email=fixture@example.invalid",
        "--skip-email",
    )
    wp("theme", "activate", "luna-frontier")
    plugins = site / "wp-content/plugins"
    plugins.mkdir(exist_ok=True)
    (plugins / "luminous-core-engine").symlink_to(
        ROOT / "plugins-embedded/luminous-core-engine"
    )
    mu = site / "wp-content/mu-plugins"
    mu.mkdir(exist_ok=True)
    loader = mu / "engine-loader.php"

    def engine_ready():
        assert wp("eval", "echo (int)taxonomy_exists('luna_spotlight');") == "1"
        wp("cli", "has-command", "luna spotlight activate")

    engine_ready()
    wp("plugin", "activate", "luminous-core-engine")
    engine_ready()
    loader.write_text(
        "<?php require_once WP_PLUGIN_DIR.'/luminous-core-engine/luminous-core-engine.php';"
    )
    engine_ready()
    wp("plugin", "deactivate", "luminous-core-engine")
    engine_ready()
    loader.write_text("<?php function luminous_core_engine_init() {}")
    assert wp("eval", "echo (int)taxonomy_exists('luna_spotlight');") == "0"
    loader.unlink()
    engine_ready()
    pinned_engine = install_pinned_mu_engine(site, wp)
    engine_ready()
    wp("rewrite", "structure", "/%year%/%monthnum%/%postname%/")
    wp(
        "--user=review",
        "eval",
        """
        $r=wp_insert_term('spotlight','category')['term_id'];
        $c=wp_insert_term('fortnite-c8s1','category',['parent'=>$r])['term_id'];
        $a=wp_insert_term('games','category')['term_id'];
        $b=wp_insert_term('news','category')['term_id'];
        foreach(%s as $i=>$id){
            $cats=$id===4553?[$a]:[$a,$r,$c];
            if(in_array($id,[4136,4291,4447]))$cats[]=$b;
            wp_insert_post(['import_id'=>$id,'post_title'=>'Review '.$id,'post_name'=>(%s)[$i],
                'post_status'=>$id===4553?'draft':'publish','post_category'=>$cats]);
            update_post_meta($id,'_node_primary_category',$a);
        }
    """
        % (IDS + [4553], json.dumps(SLUGS + ["unpublished"])),
    )
    wp("eval", "delete_option('node_missed_schedule_lock');")
    command("audit")
    assert wp("eval", "echo (int)(false === get_option('node_missed_schedule_lock'));") == "1"

    initial = state()
    assert initial[-1][1] != "publish"
    assert check_http(False, IDS)
    command("stage", "--dry-run")
    command("activate", "--dry-run")
    assert state() == initial
    assert (
        wp("eval", "echo (int)(false===get_option('luna_spotlight_snapshot_v1'));")
        == "1"
    )
    wp("config", "set", "WP_ENVIRONMENT_TYPE", "production")
    wp("config", "set", "WP_TESTS_DOMAIN", "fixture.test")
    flags = [
        "--allow-production",
        "--confirm-host=localhost",
        "--backup-verified=fixture",
        "--confirm-token=fixture",
    ]
    for verb in ("stage", "activate", "rollback"):
        command(verb, error="disabled pending")
        command(verb, *flags, error="disabled pending")
    wp("config", "delete", "WP_TESTS_DOMAIN")
    wp("config", "set", "WP_ENVIRONMENT_TYPE", "development")
    command("stage", *flags, error="cannot authorize")
    command("stage", "--unrecognized", error="unknown")
    # The service participates in an outer transaction and must not publish its writes.
    print(
        wp(
            "eval",
            r"""
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        add_option('outer_marker','sentinel');
        (new \LuminousCore\Engine\SpotlightMigration())->stage();
        $wpdb->query('ROLLBACK');
        if(get_option('outer_marker') || get_option('luna_spotlight_snapshot_v1') ||
            get_term_by('slug','fortnite-c8s1','luna_spotlight')) throw new Exception('outer rollback failed');
        echo 'Outer rollback removed marker, terms and snapshot';
    """,
        )
    )
    assert state() == initial
    assert_public_change_requires_own_transaction("activate")
    orphan = wp("term", "create", TAX, "orphan-fixture", "--porcelain")
    wp("term", "meta", "update", orphan, "_luna_spotlight_source_category", "909090")
    command("activate", error="Orphan spotlight")
    assert check_http(False, IDS)
    wp("term", "delete", TAX, orphan)
    fault = site / "wp-content/mu-plugins/fault.php"
    fault.parent.mkdir(exist_ok=True)
    fault.write_text("""<?php
        add_action('updated_option',static function($key){
            if($key==='rewrite_rules' && get_option('luna_spotlight_migration_version')) throw new RuntimeException('fixture activation failure');
        });
    """)
    command("activate", error="fixture activation failure")
    fault.unlink()
    after_failure = state()
    assert after_failure == initial
    print("Failed activation:", check_http(False, IDS))
    fault.write_text(r"""<?php
        add_filter('pre_update_option_luna_spotlight_migration_version', static function($value) {
            global $wpdb;
            [$host, $port, $socket] = $wpdb->parse_db_host(DB_HOST);
            $supervisor = new mysqli($host, DB_USER, DB_PASSWORD, DB_NAME, $port, $socket);
            $supervisor->query('KILL CONNECTION ' . mysqli_thread_id($wpdb->dbh));
            $supervisor->close();
            return $value;
        });
    """)
    try:
        command("activate", error="Migration database connection lost")
    finally:
        fault.unlink()
    assert state() == initial
    assert wp(
        "eval",
        r"""echo wp_json_encode([
            \LuminousCore\Engine\Spotlight::active(),
            get_option('luna_spotlight_legacy_paths_v1'),
            get_option('luna_spotlight_snapshot_v1'),
        ]);""",
    ) == "[false,false,false]"
    print("Disconnected activation:", check_http(False, IDS))
    command("stage")
    staged = state()
    command("stage")
    assert state() == staged
    command("activate")
    active = state()
    assert all(
        row[:-1] == initial[i][:-1] and len(row[-1]) == (0 if row[0] == 4553 else 1)
        for i, row in enumerate(active)
    )
    print("Active:", check_http(True, IDS))
    command("verify")
    assert wp(
        "eval",
        r"""$category = get_category_by_slug('fortnite-c8s1');
        $args = \LuminousCore\Engine\Spotlight::sitemap([], 'category');
        echo (int)in_array($category->term_id, $args['exclude'], true);""",
    ) == "1"
    assert_public_change_requires_own_transaction("rollback")
    assert (
        subprocess.check_output(
            [
                "curl",
                "-sS",
                "-o",
                os.devnull,
                "-w",
                "%{http_code}",
                base + OLD + "page/999/",
            ],
            text=True,
        )
        == "404"
    )
    term = str(active[0][-1][0])
    wp("term", "meta", "update", term, "_luna_spotlight_state", "draft")
    check_http(False, IDS)
    for url in (NEW, OLD + "page/999/"):
        status = subprocess.check_output(
            ["curl", "-sS", "-o", os.devnull, "-w", "%{http_code}", base + url],
            text=True,
        )
        assert status == "404", (url, status)
    sitemap = subprocess.check_output(["curl", "-fsS", base + "/wp-sitemap-taxonomies-category-1.xml"], text=True)
    assert base + OLD in sitemap
    wp("term", "meta", "update", term, "_luna_spotlight_state", "published")
    check_http(True, IDS)
    print("Draft target stays private; legacy URL and sitemap remain available until publication")
    fault.write_text("""<?php
        add_action('deleted_option',static function($key){
            if($key==='luna_spotlight_migration_version') throw new RuntimeException('fixture rollback failure');
        });
    """)
    command("rollback", error="fixture rollback failure")
    # Inject a second failure inside recovery. The CLI must report both failures;
    # closing its database connection still rolls back the uncommitted changes.
    with fault.open("a") as f:
        f.write("""
        add_filter('query',static function($sql){
            if(trim($sql)==='ROLLBACK') throw new RuntimeException('fixture recovery failure');
            return $sql;
        });
        """)
    command(
        "rollback",
        error="Recovery failed: fixture recovery failure after fixture rollback failure",
    )
    fault.unlink()
    print("Failed rollback:", check_http(True, IDS))
    command("rollback")
    assert state() == staged
    print("Rollback:", check_http(False, IDS))
    command("activate")
    repeated = state()
    assert repeated == active
    command("verify")
    print("Repeated activation:", check_http(True, IDS))
    print(
        "Six-article evidence:",
        json.dumps(
            dict(
                before=initial,
                failed_activation=after_failure,
                active=active,
                rollback=staged,
                reactivated=repeated,
            )
        ),
    )
    command("rollback")
    rehearse_approval(site, wp, command, check_http, pinned_engine)
    wp("post", "term", "remove", "4548", "category", "fortnite-c8s1")
    wp("post", "term", "add", "4553", "category", "fortnite-c8s1")
    wp("post", "term", "remove", "4197", TAX, term, "--by=id")
    wp("post", "term", "add", "1", TAX, term, "--by=id")
    command("activate", "--refresh-snapshot")
    check_http(True, [1, 4136, 4291, 4447, 4486])
    command("verify")
    command("rollback")
    wp(
        "eval",
        """
        $r=get_category_by_slug('spotlight');
        $other=wp_insert_term('second-feature','category',['parent'=>$r->term_id])['term_id'];
        wp_set_post_categories(4136,[$other],true);
    """,
    )
    wp("post", "delete", "4486", "--force")
    wp("post", "update", "4291", "--post_status=private")
    command("activate", "--refresh-snapshot")
    check_http(True, [1, 4136, 4447])
    assert len(state()[0][-1]) == 2
    # Simulate legacy data with no origin marker. Verification must demand resolution.
    wp("post", "meta", "delete", "1", "_luna_spotlight_editorial_" + term)
    command("verify", error="verification failed")
    command("rollback")
    command("activate", error="Unknown membership provenance")
    print(
        "Editorial additions, exclusions, status change, deletion and unknown provenance checked"
    )


def main():
    core = Path(os.environ["SPOTLIGHT_TEST_CORE"])
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp) / "site"
        site.mkdir()
        for name in ("wp-admin", "wp-includes"):
            shutil.copytree(core / name, site / name)
        for file in list(core.glob("wp-*.php")) + [core / "index.php"]:
            if file.name != "wp-config.php":
                shutil.copy(file, site / file.name)
        themes = site / "wp-content/themes"
        themes.mkdir(parents=True)
        (themes / "luna-frontier").symlink_to(ROOT)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        address = f"127.0.0.1:{port}"
        with subprocess.Popen(
            ["php", "-S", address, "-t", str(site), str(site / "index.php")],
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        ) as server:
            try:
                rehearse(site, "http://" + address)
            finally:
                server.terminate()


if __name__ == "__main__":
    main()
