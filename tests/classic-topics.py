#!/usr/bin/env python3
"""Exercise multi-topic classic editor saves, publication, withdrawal and topic traversal."""
import argparse
import json
import secrets
import re
import runpy
import shutil
import tempfile
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from starter_behavior import Browser, ROOT, check, cli, fixture_environment, serve, verify_unused_mariadb
structured_fixture = runpy.run_path(str(ROOT / "tests" / "structured-editor-workflow.py"))
post, stage = structured_fixture["post"], structured_fixture["stage"]


def suite(root, sessions, env, php, backend):
    driver = 'mysql' if backend == 'mariadb' else backend
    if backend == 'mariadb':
        verify_unused_mariadb(root, env, php)
    cli(root, env, php, ['bin/setup.php', 'Fiktives Themenportal', driver])
    password = secrets.token_urlsafe(27)
    cli(root, env, php, ['bin/set-password.php'], f'{password}\n{password}\n')
    with serve(root, sessions, env, php, f'classic-topics-{backend}') as url:
        admin, guest = Browser(url), Browser(url)
        admin.sign_in(password)
        topic_a = stage(admin, 0, 'Sichtbares Thema A', slug='classic-topic-a', kind='topic')
        topic_b = stage(admin, 0, 'Sichtbares Thema B', slug='classic-topic-b', kind='topic')
        hidden = stage(admin, 0, 'PRIVATE_THEME_LABEL', slug='hidden-classic-theme-label', kind='topic')
        for topic in (topic_a, topic_b):
            post(admin, f'admin.php?strukturiert={topic}', topic, 'publish-structured')

        article = 'index.php?seite=synthetische-seite'
        route_a, route_b = 'topics.php?slug=classic-topic-a', 'topics.php?slug=classic-topic-b'
        editor = 'admin.php?bereich=inhalte'
        response = admin.request(editor)
        check('name="classic_primary_topic"' in response[1], 'Classic editor missing topic controls')

        def form(title, status, primary, secondary=None):
            data = {
                **admin.editor(editor), 'title': title, 'slug': 'synthetische-seite', 'excerpt': '',
                'body': 'Fiktiver Inhalt', 'type': 'page', 'body_format': 'plain', 'status': status,
                'classic_topics_mode': 'manual', 'classic_primary_topic': primary,
            }
            if secondary is not None:
                data['classic_secondary_topics[]'] = secondary
            return data

        def request(path):
            result = guest.request(path)
            check(result[0] == 200, f'Public route failed: {path}')
            check('PRIVATE_THEME_LABEL' not in result[1] and 'hidden-classic-theme-label' not in result[1],
                  'Private topic title or slug leaked')
            return result[1]

        check(admin.request(editor, form('Ungültig', 'published', 'topic-9681453'))[0] == 422,
              'Unknown assignment accepted')
        published = admin.request(editor, form('Sichtbare Seite A', 'published', f'topic-{topic_a}', f'topic-{topic_b}'))
        check(published[0] == 303, 'Publication did not save')
        record_id = parse_qs(urlsplit(published[2]['Location']).query)['bearbeiten'][0]
        editor += '&bearbeiten=' + record_id
        a, b = request(route_a), request(route_b)
        check('Hauptthema' in a and 'Weiteres Thema' in b and all(article in page for page in [a, b]),
              'Main and secondary placement not rendered')
        check(request(article).index(route_a) < request(article).index(route_b), 'Main topic is not first')

        draft = admin.request(editor, form('Geheimer Arbeitsstand', 'draft', f'topic-{topic_b}', f'topic-{hidden}'))
        check(draft[0] == 303 and all('Geheimer Arbeitsstand' not in request(page) for page in (article, route_a, route_b)),
              'Working revision leaked')
        check('Hauptthema' in request(route_a) and 'Weiteres Thema' in request(route_b),
              'Topic placement followed the working draft')
        backup = json.loads(cli(root, env, php, ['bin/export-backup.php']))['data']
        public_backup = next(row for row in backup['versions'] if row['published'] and row['content_id'] == int(record_id))
        draft_backup = next(row for row in backup['working_drafts'] if row['content_id'] == int(record_id))
        check(public_backup['snapshot']['classic_topics']['primary'] == f'topic-{topic_a}' and
              draft_backup['snapshot']['classic_topics']['primary'] == f'topic-{topic_b}',
              'Portable backup did not preserve distinct assignments')
        rendered = admin.request(editor)[1]
        check(f'value="topic-{topic_b}" selected' in rendered and f'value="topic-{hidden}" checked' in rendered,
              'Saved working assignment missing in the editor')
        versions = re.findall(r'name="version_id" value="(\d+)"', rendered)
        check(len(versions) >= 2, 'Topic changes did not produce immutable revisions')
        comparison = admin.request(f'{editor}&version_a={versions[-1]}&version_b={versions[0]}')
        check(comparison[0] == 200 and 'Themenzuordnung · vorher' in comparison[1],
              'Topic changes missing in the revision comparison')
        check(admin.request(editor, form('Sichtbare Seite B', 'published', f'topic-{topic_b}', f'topic-{hidden}'))[0] == 303,
              'Could not publish changed topics')
        check(article not in request(route_a) and article in request(route_b), 'Old public topic placement left behind')
        check(route_b in request(article) and route_a not in request(article), 'Public topic links did not update')
        restore = admin.request(editor, {
            'csrf': admin.editor(editor)['csrf'], 'action': 'restore-version', 'content_id': record_id,
            'expected_version': admin.editor(editor)['version'], 'version_id': versions[-1],
        })
        check(restore[0] == 303 and f'value="topic-{topic_a}" selected' in admin.request(editor)[1],
              'Historic assignment not restored as a draft')
        check(article in request(route_b) and article not in request(route_a), 'Restore changed public placement')
        check(admin.request(editor, form('Ohne Themen', 'published', ''))[0] == 303, 'Cannot clear topic assignment')
        check(all(article not in request(route) for route in [route_a, route_b]), 'Manual empty assignment kept old links')
        reset = form('Projektvorgabe', 'published', '')
        reset['classic_topics_mode'] = 'default'
        check(admin.request(editor, reset)[0] == 303, 'Cannot reset to project defaults')
        check('value="default" selected' in admin.request(editor)[1], 'Reset was not stored')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--backend', required=True, choices=('json', 'sqlite', 'mariadb'))
    args = parser.parse_args()
    php = shutil.which('php')
    check(php, 'PHP is required')
    with tempfile.TemporaryDirectory(prefix='classic-topics-') as tmp:
        parent = Path(tmp)
        root, sessions = parent / 'site', parent / 'sessions'
        root.mkdir()
        sessions.mkdir()
        for folder in ('app', 'bin', 'public'):
            shutil.copytree(ROOT / folder, root / folder)
        (root / 'var').mkdir()
        suite(root, sessions, fixture_environment(args.backend), php, args.backend)
    print(f'{args.backend}: classic editor topic assignment and immutable public projection passed')
