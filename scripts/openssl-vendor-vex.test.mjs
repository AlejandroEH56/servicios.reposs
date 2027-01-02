import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { vendorVex } from './openssl-vendor-vex.mjs';

const now = new Date('2027-01-01T12:00:00Z');
const layers = ['sha256:' + 'b'.repeat(64)];
const inspection = { RootFS: { Layers: layers } };
const config = Buffer.from(JSON.stringify({ rootfs: { diff_ids: layers } }));
const imageID = 'sha256:' + createHash('sha256').update(config).digest('hex');
const applets = 'cat\nls\nsh\nssl_client\n';

function fixture(name = 'backend', distro = '3.25.1', busybox = '1.38.0-r13') {
  const image = 'servicios-' + name + ':fixture';
  const artifacts = ['libcrypto3', 'libssl3', 'busybox', 'busybox-binsh', 'ssl_client'];
  if (name === 'backend') artifacts.push('openssl');
  const sbom = {source: {type: 'image', metadata: {manifestDigest: 'sha256:' + 'a'.repeat(64),
    tags: [image], config: config.toString('base64'), imageID}},
    artifacts: artifacts.map(pkg => {
      const parent = ['busybox', 'busybox-binsh', 'ssl_client'].includes(pkg) ? 'busybox' : 'openssl';
      const version = parent === 'openssl' ? '3.5.10-r101' : busybox;
      return {name: pkg, type: 'apk', version, purl: 'pkg:apk/alpine/' + pkg + '@' + version
        + '?arch=x86_64&distro=alpine-' + distro + (pkg === parent ? '' : '&upstream=' + parent)};
    })};
  return [sbom, image, inspection, applets, now];
}

test('only the vendor backport is fixed and only BusyBox httpd is classified absent', () => {
  for (const args of [fixture(), fixture('proxy', '3.23.8', '1.37.0-r34'), fixture('antivirus', '3.24.4', '1.37.0-r35')]) {
    const {statements} = vendorVex(...args);
    assert.equal(statements.length, 2);
    const [ssl, busybox] = statements;
    assert.equal(ssl.vulnerability.name, 'CVE-2026-120664');
    assert.equal(ssl.status, 'fixed');
    assert.equal(ssl.products.length, args[1].includes('backend') ? 3 : 2);
    assert.ok(ssl.products.every(p => p['@id'].includes('@3.5.10-r101?')));
    assert.equal(busybox.vulnerability.name, 'CVE-2026-157324');
    assert.equal(busybox.status, 'not_affected');
    assert.equal(busybox.products.length, 3);
    assert.equal(busybox.justification, 'vulnerable_code_not_present');
  }
});

test('missing, duplicate, unpatched, mixed and changed packages block classification', () => {
  for (const pkg of fixture()[0].artifacts) {
    const args = fixture();
    const inventory = args[0].artifacts;
    const entry = inventory.find(p => p.name === pkg.name);
    inventory.push(entry);
    assert.throws(() => vendorVex(...args), /inventory/);
    inventory.pop();
    entry.version = '3.5.10-r0';
    assert.throws(() => vendorVex(...args), /inventory/);
    entry.version = pkg.version;
    entry.purl += '&unknown=yes';
    assert.throws(() => vendorVex(...args), /inventory/);
    inventory.splice(inventory.indexOf(entry), 1);
    assert.throws(() => vendorVex(...args), /inventory/);
  }
  assert.throws(() => vendorVex(...fixture('proxy', '3.23.8', '1.37.0-r35')), /inventory/);
});

test('httpd, incomplete evidence, mismatched images and the review deadline fail closed', () => {
  for (const list of ['', 'httpd\nsh\nls', applets + 'httpd\n', applets + '/usr/sbin/httpd\n']) {
    const args = fixture();
    args[3] = list;
    assert.throws(() => vendorVex(...args), /httpd/);
  }
  const args = fixture();
  args[4] = new Date('2027-01-27T00:00:00Z');
  assert.throws(() => vendorVex(...args), /expired/);
  const foreign = fixture('other');
  assert.throws(() => vendorVex(...foreign), /Unexpected/);
  const mismatch = fixture();
  mismatch[2] = {RootFS: {Layers: []}};
  assert.throws(() => vendorVex(...mismatch), /layers/);
  const damaged = fixture();
  damaged[0].source.metadata.imageID = 'sha256:' + 'c'.repeat(64);
  assert.throws(() => vendorVex(...damaged), /layers/);
});
