"""AI-attribution policy checks against real Git repositories (SHA-1 and SHA-256)."""
import contextlib
import io
import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "scripts"))
import check_attribution as attribution

ROOT = Path(__file__).resolve().parents[1]


class AttributionTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)
        self.git("init", "--quiet", "--initial-branch=main")
        self.git("config", "user.name", "Fixture Human")
        self.git("config", "user.email", "human@example.test")
        self.base = self.commit("Trusted base")

    def git(self, *arguments, env=None, input=None, cwd=None):
        return subprocess.run(
            ["git", *arguments],
            cwd=cwd or self.root,
            env=env,
            input=input,
            capture_output=True,
            text=True,
            check=True,
        ).stdout.strip()

    def commit(
        self,
        message,
        *,
        author_name="Fixture Human",
        author_email="human@example.test",
        committer_name="Fixture Human",
        committer_email="human@example.test",
        cwd=None,
    ):
        environment = {
            **os.environ,
            "GIT_AUTHOR_NAME": author_name,
            "GIT_AUTHOR_EMAIL": author_email,
            "GIT_COMMITTER_NAME": committer_name,
            "GIT_COMMITTER_EMAIL": committer_email,
        }
        self.git("commit", "--quiet", "--allow-empty", "--file", "-", env=environment, input=message, cwd=cwd)
        return self.git("rev-parse", "HEAD", cwd=cwd)

    def inspect(self, base=None, head="HEAD"):
        return attribution.inspect_range(self.root, base or self.base, head)

    def audit(self, head="HEAD"):
        return attribution.inspect_history(self.root, head)

    @staticmethod
    def github_commit(
        sha,
        parents=(),
        *,
        message="Remote change",
        author_name="Fixture Human",
        author_email="human@example.test",
        committer_name="Fixture Human",
        committer_email="human@example.test",
    ):
        return {
            "sha": sha,
            "author": {"name": author_name, "email": author_email},
            "committer": {"name": committer_name, "email": committer_email},
            "message": message,
            "parents": [{"sha": parent} for parent in parents],
            "tree": {"sha": "f" * len(sha), "url": "https://example.test/untrusted"},
            "url": "https://example.test/untrusted",
        }

    def test_diagnostic_base_range_excludes_earlier_commits_but_audit_does_not(self):
        old = self.commit(
            "Old attribution\n\nCo-Authored-By: Claude <noreply@anthropic.com>",
            author_name="Claude",
            author_email="noreply@anthropic.com",
            committer_name="Claude",
            committer_email="noreply@anthropic.com",
        )
        self.commit("Prospective human change")
        findings, count = self.inspect(old)
        self.assertEqual(findings, [])
        self.assertEqual(count, 1)

        findings, count = self.audit()
        self.assertEqual(count, 3)
        self.assertTrue(findings)

    def test_divergent_pr_base_scans_commits_reachable_only_from_head(self):
        divergent_base = self.commit("Target branch advanced")
        self.git("switch", "--quiet", "-c", "topic", self.base)
        head = self.commit("Topic branch change")
        findings, count = self.inspect(divergent_base, head)
        self.assertEqual(findings, [])
        self.assertEqual(count, 1)

    def test_sha256_repository_and_64_char_github_history_audit(self):
        sha256_root = Path(tempfile.mkdtemp(dir=self.root))
        self.git("init", "--quiet", "--object-format=sha256", "--initial-branch=main", cwd=sha256_root)
        self.git("config", "user.name", "Fixture Human", cwd=sha256_root)
        self.git("config", "user.email", "human@example.test", cwd=sha256_root)
        base_sha = self.commit("SHA-256 base", cwd=sha256_root)
        self.assertEqual(len(base_sha), 64)

        proposed = "a" * 64
        response = self.github_commit(proposed, (base_sha,))
        with mock.patch.object(attribution, "_fetch_github_commit", return_value=response) as fetched:
            findings, count = attribution.inspect_github_history(
                sha256_root,
                "HEAD",
                proposed,
                "xormania/symfony-dev",
                "https://api.github.test",
                "fixture-token",
            )
        self.assertEqual(findings, [])
        self.assertEqual(count, 2)
        fetched.assert_called_once_with("xormania/symfony-dev", proposed, "https://api.github.test", "fixture-token")

    def test_github_history_traverses_both_merge_parents_as_metadata(self):
        head = "a" * 40
        left = "b" * 40
        right = "c" * 40
        responses = {
            head: self.github_commit(head, (left, right)),
            left: self.github_commit(
                left,
                (self.base,),
                committer_name="Codex",
            ),
            right: self.github_commit(
                right,
                (self.base,),
                message="Remote change\n\nGenerated by Claude Code",
                author_name="Claude",
            ),
        }

        def fetch(repository, sha, api_url, token):
            self.assertEqual(repository, "xormania/symfony-dev")
            self.assertEqual(api_url, "https://api.github.test/api/v3")
            self.assertEqual(token, "fixture-token")
            return responses[sha]

        with mock.patch.object(attribution, "_fetch_github_commit", side_effect=fetch) as fetched:
            findings, count = attribution.inspect_github_history(
                self.root,
                "HEAD",
                head,
                "xormania/symfony-dev",
                "https://api.github.test/api/v3/",
                "fixture-token",
            )
        self.assertEqual(count, 4)
        self.assertEqual({call.args[1] for call in fetched.call_args_list}, {head, left, right})
        self.assertNotIn(self.base, {call.args[1] for call in fetched.call_args_list})
        self.assertCountEqual(
            [finding.kind for finding in findings],
            ["author identity", "committer identity", "AI generation signature"],
        )

    def test_github_history_stops_at_every_locally_trusted_commit(self):
        proposed = "d" * 40
        response = self.github_commit(proposed, (self.base,))
        with mock.patch.object(
            attribution,
            "_fetch_github_commit",
            return_value=response,
        ) as fetched:
            findings, count = attribution.inspect_github_history(
                self.root,
                "HEAD",
                proposed,
                "xormania/symfony-dev",
                "https://api.github.test",
                "fixture-token",
            )
        self.assertEqual(findings, [])
        self.assertEqual(count, 2)
        fetched.assert_called_once_with(
            "xormania/symfony-dev",
            proposed,
            "https://api.github.test",
            "fixture-token",
        )

    def test_github_history_rejects_response_sha_mismatch(self):
        proposed = "d" * 64
        response = self.github_commit("e" * 64, (self.base,))
        with mock.patch.object(attribution, "_fetch_github_commit", return_value=response), \
                self.assertRaisesRegex(
                    attribution.AttributionCheckError,
                    "does not match requested",
                ):
            attribution.inspect_github_history(
                self.root,
                "HEAD",
                proposed,
                "xormania/symfony-dev",
                "https://api.github.test",
                "fixture-token",
            )

    def test_github_history_fails_closed_on_malformed_or_unavailable_metadata(self):
        proposed = "d" * 40
        malformed = self.github_commit(proposed, (self.base,))
        malformed["parents"] = [{"url": "https://example.test/no-sha"}]
        cases = (
            (malformed, "parent 0 SHA"),
            (attribution.AttributionCheckError("fixture API failure"), "fixture API failure"),
        )
        for result, diagnostic in cases:
            with self.subTest(diagnostic=diagnostic), mock.patch.object(
                attribution,
                "_fetch_github_commit",
                side_effect=result if isinstance(result, Exception) else None,
                return_value=None if isinstance(result, Exception) else result,
            ), self.assertRaisesRegex(attribution.AttributionCheckError, diagnostic):
                attribution.inspect_github_history(
                    self.root,
                    "HEAD",
                    proposed,
                    "xormania/symfony-dev",
                    "https://api.github.test",
                    "fixture-token",
                )

    def test_github_history_requires_strict_head_repository_and_api_origin(self):
        cases = (
            ("short", "xormania/symfony-dev", "https://api.github.test", "40- or 64-character"),
            ("a" * 50, "xormania/symfony-dev", "https://api.github.test", "40- or 64-character"),
            ("d" * 40, "xormania/symfony-dev/extra", "https://api.github.test", "OWNER/REPOSITORY"),
            ("d" * 64, "xormania/symfony-dev", "http://api.github.test", "HTTPS API origin"),
        )
        for head, repository, api_url, diagnostic in cases:
            with self.subTest(diagnostic=diagnostic), self.assertRaisesRegex(
                attribution.AttributionCheckError,
                diagnostic,
            ):
                attribution.inspect_github_history(
                    self.root,
                    "HEAD",
                    head,
                    repository,
                    api_url,
                    "fixture-token",
                )

    def test_github_history_fails_closed_at_remote_commit_limit(self):
        proposed = "d" * 40
        parent = "e" * 40
        response = self.github_commit(proposed, (parent,))
        with mock.patch.object(attribution, "MAX_REMOTE_COMMITS", 1), mock.patch.object(
            attribution,
            "_fetch_github_commit",
            return_value=response,
        ) as fetched, self.assertRaisesRegex(
            attribution.AttributionCheckError,
            "remote audit limit",
        ):
            attribution.inspect_github_history(
                self.root,
                "HEAD",
                proposed,
                "xormania/symfony-dev",
                "https://api.github.test",
                "fixture-token",
            )
        fetched.assert_called_once()

    def test_github_commit_request_keeps_token_on_fixed_api_url(self):
        proposed = "d" * 64
        url = (
            "https://api.github.test/api/v3/repos/xormania/symfony-dev/"
            f"git/commits/{proposed}"
        )
        response = mock.MagicMock()
        response.__enter__.return_value = response
        response.geturl.return_value = url
        response.read.return_value = json.dumps(self.github_commit(proposed)).encode()
        opener = mock.MagicMock()
        opener.open.return_value = response
        with mock.patch.object(
            attribution.urllib.request,
            "build_opener",
            return_value=opener,
        ) as build_opener:
            payload = attribution._fetch_github_commit(
                "xormania/symfony-dev",
                proposed,
                "https://api.github.test/api/v3",
                "fixture-token",
            )
        self.assertEqual(payload["sha"], proposed)
        request = opener.open.call_args.args[0]
        self.assertEqual(request.full_url, url)
        self.assertEqual(request.get_header("Authorization"), "Bearer fixture-token")
        redirect_handler = build_opener.call_args.args[0]
        self.assertIsNone(redirect_handler.redirect_request(
            request,
            None,
            302,
            "Found",
            {},
            "https://example.test/untrusted",
        ))

    def test_author_and_committer_identities_are_checked_independently(self):
        author_commit = self.commit(
            "Authored change",
            author_name="cLaUdE Opus",
            author_email="person@example.test",
        )
        findings, count = self.inspect(head=author_commit)
        self.assertEqual(count, 1)
        self.assertEqual([finding.kind for finding in findings], ["author identity"])

        committer_commit = self.commit(
            "Committed change",
            committer_name="release automation",
            committer_email="codex@OPENAI.com",
        )
        findings, count = self.inspect(author_commit, committer_commit)
        self.assertEqual(count, 1)
        self.assertEqual([finding.kind for finding in findings], ["committer identity"])

    def test_each_named_ai_persona_or_provider_is_an_identity_violation(self):
        previous = self.base
        for name in (
            "Claude",
            "Claude AI",
            "Claude Code v1",
            "claude[bot]",
            "Anthropic Claude",
            "anthropic-ai[bot]",
            "claude-code-action[bot]",
            "anthropic-release[bot]",
            "ANTHROPIC",
            "Codex",
            "GPT-5 Codex",
            "OpenAI Codex AI",
            "OpenAI Codex Agent",
            "codex[bot]",
            "OpenAI-Codex-Review[bot]",
            "OpenAI",
            "OpenAI GPT-5",
            "Grok",
            "Grok AI",
            "grok[bot]",
            "xAI-Grok-Automation[bot]",
            "xAI",
        ):
            with self.subTest(name=name):
                head = self.commit(
                    "Identity check",
                    author_name=name,
                    author_email="automation@example.test",
                )
                findings, count = self.inspect(previous, head)
                self.assertEqual(count, 1)
                self.assertEqual([finding.kind for finding in findings], ["author identity"])
                previous = head

    def test_versioned_identity_suffixes_preserve_existing_name_grammar(self):
        previous = self.base
        for name in (
            "Claude v1-(AI)",
            "Codex 1.2-(AI)",
            "Grok 2-(AI)",
        ):
            with self.subTest(name=name):
                head = self.commit(
                    "Versioned identity check",
                    author_name=name,
                    author_email="automation@example.test",
                )
                findings, count = self.inspect(previous, head)
                self.assertEqual(count, 1)
                self.assertEqual([finding.kind for finding in findings], ["author identity"])
                previous = head

    def test_identity_name_matching_is_bounded_for_adversarial_suffixes(self):
        probe = (
            "import sys\n"
            "sys.path.insert(0, sys.argv[1])\n"
            "import check_attribution as attribution\n"
            "name = sys.argv[2] + '\\t0' + '-0' * 10_000 + '@'\n"
            "assert attribution._identity_label(name, '') is None\n"
        )
        for name in ("claude", "codex", "grok"):
            with self.subTest(name=name):
                subprocess.run(
                    [sys.executable, "-c", probe, str(ROOT / "scripts"), name],
                    capture_output=True,
                    text=True,
                    check=True,
                    timeout=2,
                )

    def test_realistic_ai_bot_and_noreply_email_variants_are_rejected(self):
        previous = self.base
        for email in (
            "noreply@anthropic.com",
            "claude-code@noreply.anthropic.com",
            "41898282+claude-code[bot]@users.noreply.github.com",
            "claude-code-action[bot]@noreply.github.com",
            "noreply+codex@openai.com",
            "openai-codex[bot]@users.noreply.github.com",
            "grok@noreply.x.ai",
            "xai-grok[bot]@noreply.gitlab.com",
        ):
            with self.subTest(email=email):
                head = self.commit(
                    "Bot email check",
                    author_name="release automation",
                    author_email=email,
                )
                findings, count = self.inspect(previous, head)
                self.assertEqual(count, 1)
                self.assertEqual([finding.kind for finding in findings], ["author identity"])
                previous = head

    def test_human_names_and_vendor_employee_emails_are_allowed(self):
        human = self.commit(
            "Research attribution policy",
            author_name="Claude Shannon",
            author_email="123+claude@users.noreply.github.com",
            committer_name="Alice Example",
            committer_email="alice@anthropic.com",
        )
        findings, count = self.inspect(head=human)
        self.assertEqual(count, 1)
        self.assertEqual(findings, [])

        named_humans = self.commit(
            "Keep human names distinct from tool identities",
            author_name="Claude Shannon",
            author_email="claude.shannon@example.test",
            committer_name="OpenAI Researcher Alice",
            committer_email="alice@example.test",
        )
        findings, count = self.inspect(human, named_humans)
        self.assertEqual(count, 1)
        self.assertEqual(findings, [])

        trailers = self.commit(
            "Keep accountable human trailers\n\n"
            "Co-authored-by: Claude Shannon <claude@example.test>\n"
            "Signed-off-by: Alice Example <alice@openai.com>",
        )
        findings, count = self.inspect(named_humans, trailers)
        self.assertEqual(count, 1)
        self.assertEqual(findings, [])

        prose = self.commit(
            "Generated by tools/generate-command-guide.php for OpenAI compatibility\n\n"
            "Written by Claude Shannon\n"
            "Co-authored by Claude Shannon",
        )
        findings, count = self.inspect(trailers, prose)
        self.assertEqual(count, 1)
        self.assertEqual(findings, [])

    def test_attribution_patterns_and_case_variants_in_commit_messages(self):
        cases = {
            "cO-aUtHoReD-bY: cLaUdE Opus <bot@example.test>": "AI attribution trailer",
            "Codex-Session-ID: task_123": "AI session trailer",
            "🤖 gEnErAtEd WiTh Grok": "AI generation signature",
            "Assisted by Claude Code": "AI generation signature",
            "Built with OpenAI Codex": "AI generation signature",
            "Created by Grok": "AI generation signature",
            "Powered by xAI": "AI generation signature",
            "Generated using Claude Code": "AI generation signature",
            "Written by Grok": "AI generation signature",
            "Authored by Codex": "AI generation signature",
            "AI-generated by Claude Code": "AI generation signature",
            "AI generated by Claude Code": "AI generation signature",
            "This commit was generated via Codex": "AI generation signature",
            "Generated by GPT-5 Codex": "AI generation signature",
            "Generated by Claude Code v1": "AI generation signature",
            "Generated by **Claude Code**.": "AI generation signature",
            "Generated with OpenAI Codex!": "AI generation signature",
            "Authored by `Codex`.": "AI generation signature",
            "Generated with [Claude Code](https://claude.ai/code)": "AI generation signature",
            "_Generated by [Claude Code](https://claude.ai/code/session_123)_": "AI generation signature",
            "Generated by Claude Code via API": "AI generation signature",
            "*Generated by Claude Code*": "AI generation signature",
            "**Created with OpenAI Codex**": "AI generation signature",
            "Generated-With: Claude Code": "AI generation signature",
            "Created-With: **OpenAI Codex**": "AI generation signature",
            "Implemented-By: [Grok](https://grok.com)": "AI attribution trailer",
            "Co-Authored-By: Claude Code (AI assistant) <human@example.test>": "AI attribution trailer",
            "Reviewed-By: Claude <noreply@anthropic.com> (automated suggestion)": "AI attribution trailer",
            "OpenAI-Codex-Session-ID: session_abc123": "AI session trailer",
            "OpenAI_Codex_Session: session_abc": "AI session trailer",
            "Claude-Session: https://example.test/session/abc": "AI session trailer",
            "Claude-Task-ID: task_123": "AI task trailer",
            "Codex-Task: task_fix_attribution": "AI task trailer",
            "OpenAI-Codex-Task-URL: https://chatgpt.com/codex/tasks/task_123": "AI task trailer",
            "https://chatgpt.com/codex/tasks/task_123": "AI session URL",
            "Reviewed-By: xAI <bot@example.test>": "AI attribution trailer",
            "Reviewed-by: Alice <alice@example.test> https://claude.ai/share/abc": "AI session URL",
        }
        previous = self.base
        for message, expected in cases.items():
            with self.subTest(message=message):
                head = self.commit("Change\n\n" + message)
                findings, count = self.inspect(previous, head)
                self.assertEqual(count, 1)
                self.assertIn(expected, [finding.kind for finding in findings])
                previous = head

    def test_wrapped_markdown_attribution_is_rejected(self):
        messages = (
            "Change\n\n_Generated by [Claude\nCode](https://claude.ai/code/session_123)_",
            "Change\n\n**Created with [OpenAI\nCodex](https://chatgpt.com/codex/tasks/task_123)**",
            "Change\n\nGenerated by\nGrok",
        )
        previous = self.base
        for message in messages:
            with self.subTest(message=message):
                head = self.commit(message)
                findings, count = self.inspect(previous, head)
                self.assertEqual(count, 1)
                self.assertEqual(
                    [finding.kind for finding in findings],
                    ["AI generation signature"],
                )
                previous = head

    def test_merge_commit_is_included(self):
        self.git("switch", "--quiet", "-c", "topic")
        self.commit("Topic change")
        self.git("switch", "--quiet", "main")
        self.commit("Mainline change")
        environment = {
            **os.environ,
            "GIT_AUTHOR_NAME": "Fixture Human",
            "GIT_AUTHOR_EMAIL": "human@example.test",
            "GIT_COMMITTER_NAME": "Fixture Human",
            "GIT_COMMITTER_EMAIL": "human@example.test",
        }
        self.git(
            "merge",
            "--quiet",
            "--no-ff",
            "topic",
            "-m",
            "Merge topic\n\nGenerated by OpenAI Codex",
            env=environment,
        )
        merge = self.git("rev-parse", "HEAD")
        findings, count = self.inspect()
        self.assertEqual(count, 3)
        self.assertTrue(any(finding.source.startswith(f"commit {merge[:12]}") for finding in findings))
        self.assertIn("AI generation signature", [finding.kind for finding in findings])

    def test_pr_title_and_body_are_checked(self):
        event = self.root / "event.json"
        event.write_text(json.dumps({
            "pull_request": {
                "title": "Document OpenAI and Claude compatibility",
                "body": "Implementation details.\n\nClaude-Session: https://claude.ai/code/session_123",
            }
        }))
        findings = attribution.inspect_event(event)
        self.assertEqual(len(findings), 1)
        self.assertEqual(findings[0].kind, "AI session trailer")
        self.assertIn("pull request body line 3", findings[0].source)

        event.write_text(json.dumps({
            "pull_request": {
                "title": "Generated by Codex",
                "body": "The OpenAI client remains compatible.",
            }
        }))
        findings = attribution.inspect_event(event)
        self.assertEqual(len(findings), 1)
        self.assertEqual(findings[0].kind, "AI generation signature")
        self.assertIn("pull request title line 1", findings[0].source)

    def test_pr_actor_is_checked_but_dependabot_is_allowed(self):
        event = self.root / "event.json"
        for login in ("claude-code-action[bot]", "openai-codex[bot]", "xai-grok[bot]"):
            with self.subTest(login=login):
                event.write_text(json.dumps({"pull_request": {
                    "user": {"login": login},
                    "title": "Update dependencies",
                    "body": None,
                }}))
                findings = attribution.inspect_event(event)
                self.assertEqual([finding.kind for finding in findings], ["AI actor identity"])

        for login in ("dependabot[bot]", "dependabot-preview[bot]"):
            with self.subTest(login=login):
                event.write_text(json.dumps({"pull_request": {
                    "user": {"login": login},
                    "title": "Bump a dependency",
                    "body": None,
                }}))
                self.assertEqual(attribution.inspect_event(event), [])

    def test_ordinary_prose_and_dependabot_are_allowed(self):
        head = self.commit(
            "Document Claude Code, OpenAI Codex, Anthropic, Grok, and xAI support\n\n"
            "The reference is generated by tools/generate-command-guide.php, and the OpenAI client "
            "uses a session token.\n\nSigned-off-by: dependabot[bot] "
            "<49699333+dependabot[bot]@users.noreply.github.com>",
            author_name="dependabot[bot]",
            author_email="49699333+dependabot[bot]@users.noreply.github.com",
            committer_name="dependabot[bot]",
            committer_email="49699333+dependabot[bot]@users.noreply.github.com",
        )
        findings, count = self.inspect(head=head)
        self.assertEqual(count, 1)
        self.assertEqual(findings, [])

        event = self.root / "allowed-event.json"
        event.write_text(json.dumps({"pull_request": {
            "title": "Explain Grok and Codex integrations",
            "body": "This documentation compares Claude with OpenAI APIs.",
        }}))
        self.assertEqual(attribution.inspect_event(event), [])

    def test_fenced_examples_and_factual_session_prose_are_allowed(self):
        message = (
            "Document prohibited metadata examples\n\n"
            "```text\n"
            "Co-authored-by: Claude <noreply@anthropic.com>\n"
            "Generated-With: OpenAI Codex\n"
            "https://claude.ai/code/session_example\n"
            "```\n\n"
            "~~~markdown\n"
            "_Generated by [Grok](https://grok.com/session/example)_\n"
            "~~~\n\n"
            "Claude session: this section explains cache behavior.\n"
            "Claude-Session: this section explains cache behavior.\n"
            "OpenAI-Codex-Session: compatibility documentation only."
        )
        head = self.commit(message)
        findings, count = self.inspect(head=head)
        self.assertEqual(count, 1)
        self.assertEqual(findings, [])

    def test_cli_reports_clear_diagnostics_and_nonzero_exit(self):
        head = self.commit("Change\n\nGENERATED BY CLAUDE CODE")
        stderr = io.StringIO()
        with contextlib.redirect_stderr(stderr):
            status = attribution.main([
                "--repository", str(self.root),
                "--audit",
                "--head", head,
            ])
        self.assertEqual(status, 1)
        self.assertIn("AI attribution is not permitted", stderr.getvalue())
        self.assertIn(head[:12], stderr.getvalue())
        self.assertIn("AI generation signature", stderr.getvalue())

    def test_non_pr_event_and_null_pr_body_are_safe(self):
        event = self.root / "event.json"
        event.write_text(json.dumps({"ref": "refs/heads/main"}))
        self.assertEqual(attribution.inspect_event(event), [])
        event.write_text(json.dumps({"pull_request": {"title": "Safe", "body": None}}))
        self.assertEqual(attribution.inspect_event(event), [])
        event.write_text("[]")
        with self.assertRaisesRegex(attribution.AttributionCheckError, "must be an object"):
            attribution.inspect_event(event)

    def test_repository_wiring_uses_trusted_base_code_and_disables_default_footer(self):
        settings = json.loads((ROOT / ".claude/settings.json").read_text())
        self.assertEqual(settings["attribution"], {
            "commit": "",
            "pr": "",
            "sessionUrl": False,
        })

        trusted = (ROOT / ".github/workflows/attribution.yml").read_text()
        self.assertIn("pull_request_target:", trusted)
        self.assertIn("checks: write", trusted)
        self.assertIn("ref: ${{ github.event.repository.default_branch }}", trusted)
        self.assertIn("persist-credentials: false", trusted)
        self.assertIn('-f head_sha="$EXPECTED_HEAD_SHA"', trusted)
        self.assertIn('--github-head "$EXPECTED_HEAD_SHA"', trusted)
        self.assertIn('--github-repository "$GITHUB_REPOSITORY"', trusted)
        self.assertIn("^[0-9a-fA-F]{40}$|^[0-9a-fA-F]{64}$", trusted)
        self.assertNotIn("github.event.pull_request.head.repo.full_name", trusted)
        self.assertNotIn("git fetch", trusted)
        self.assertNotIn("FETCH_HEAD", trusted)
        self.assertNotIn("refs/pull/", trusted)
        self.assertNotIn("ref: ${{ github.event.pull_request.head.sha }}", trusted)

        ci = (ROOT / ".github/workflows/ci.yml").read_text()
        self.assertIn("needs: [changes, lint, test, harness, archive-consumer]", ci)
        self.assertIn('test "$LINT" = success', ci)


if __name__ == "__main__":
    unittest.main()
