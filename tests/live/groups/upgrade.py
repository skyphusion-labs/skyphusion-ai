"""Check 9: upgrade a site from an older release."""
import os

from api import check, guard, say
from wpsite import Site, changes, settled, short, snapshot, status_value

DEFAULT = True
CHECKS = [
    '9.the old release made an index',
    '9.same address after the upgrade: no hold, a save is stored',
    '9.changed address after the upgrade: hold, and no change',
]


def check9(w):
    iup = w.prefix + '-up'
    old = os.environ.get('SKYPHUSION_LIVE_OLD_REF', 'v0.9.6')
    w.archive('old', old)
    u1 = Site(w, 'up')
    u1.install(zipname='old', embed_index=iup, posts=10)
    u1.fill()
    version = u1.wp('plugin', 'get', 'skyphusion-ai', '--field=version').strip()
    ids = settled(w, iup)
    check('9.the old release made an index', version == old.lstrip('v') and len(ids) >= 1, (version, len(ids)))
    say('9.info: vectors of the %s index after its run: %d' % (old, len(ids)))
    u2 = u1.copy('up2')
    for site in (u1, u2):
        site.wp('plugin', 'install', w.work + '/new.zip', '--force')
    st = u1.embed('status')
    m = u1.mark()
    pid = u1.wp('post', 'list', '--post_status=publish', '--s=live post 3', '--field=ID').split()[-1]
    u1.wp('post', 'update', pid, '--post_content=Upgraded at the same address.', '--user=admin')
    u1.cron_due()
    check('9.same address after the upgrade: no hold, a save is stored', status_value(st, 'embed_hold') is None and any('/%s/upsert' % iup in r['url'] for r in changes(u1.rows(m))), (status_value(st, 'embed_hold'), st[:200], short(changes(u1.rows(m)))))
    settled(w, iup)
    before = snapshot(w, iup)
    st = u2.embed('status')
    m = u2.mark()
    u2.wp('post', 'update', pid, '--post_content=Upgraded at a changed address.', '--user=admin')
    u2.wp('post', 'delete', pid, '--user=admin')
    u2.cron_due()
    after = snapshot(w, iup)
    check('9.changed address after the upgrade: hold, and no change', status_value(st, 'embed_hold') == 'address' and not changes(u2.rows(m)) and before['sample'] == after['sample'] and before['ids'] == after['ids'], (st[-150:], short(changes(u2.rows(m)))))


def run(w):
    guard('9.upgrade', check9, w)
