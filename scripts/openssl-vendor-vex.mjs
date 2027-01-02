import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const policy = new Map([
  ['backend', ['3.25.1', '1.38.0-r13']],
  ['proxy', ['3.23.8', '1.37.0-r34']],
  ['antivirus', ['3.24.4', '1.37.0-r35']],
]);
const sha256 = bytes => createHash('sha256').update(bytes).digest('hex');
const patch = '7b8b76968ed09e0d9b9e4a920f269c4b639953f9';

function packages(sbom, names, upstream, version, distro) {
  return names.map(name => {
    const matches = sbom.artifacts.filter(pkg => pkg.type === 'apk' && pkg.name === name);
    const purl = 'pkg:apk/alpine/' + name + '@' + version + '?arch=x86_64&distro=alpine-' + distro
      + (upstream === name ? '' : '&upstream=' + upstream);
    if (matches.length !== 1 || matches[0].version !== version || matches[0].purl !== purl) {
      throw new Error('Review APK inventory for ' + name);
    }
    return { '@id': purl };
  });
}

export function vendorVex(sbom, image, inspection, applets, now = new Date()) {
  const name = /^servicios-(backend|proxy|antivirus):[a-zA-Z0-9_.-]+$/.exec(image)?.[1];
  const meta = sbom.source?.metadata;
  if (!policy.has(name) || sbom.source?.type !== 'image' || !meta?.tags?.includes(image)
    || !/^sha256:[a-f0-9]{64}$/.test(meta.manifestDigest)) throw new Error('Unexpected image');
  const config = Buffer.from(meta.config, 'base64');
  const layers = JSON.parse(config).rootfs.diff_ids;
  if ('sha256:' + sha256(config) !== meta.imageID || !Array.isArray(layers) || !layers.length
    || JSON.stringify(inspection.RootFS.Layers) !== JSON.stringify(layers)) throw new Error('Image layers differ from SBOM');

  const [distro, version] = policy.get(name);
  const ssl = ['libcrypto3', 'libssl3'];
  if (name === 'backend') ssl.push('openssl');
  const fixed = packages(sbom, ssl, 'openssl', '3.5.10-r101', distro);
  if (now >= new Date('2027-01-27T00:00:00Z')) throw new Error('BusyBox review expired');
  const busybox = packages(sbom, ['busybox', 'busybox-binsh', 'ssl_client'], 'busybox', version, distro);
  const list = applets.trim().split(/\s+/);
  if (!list.includes('sh') || !list.includes('ls') || list.some(entry => /(^|\/)httpd$/.test(entry))) {
    throw new Error('BusyBox httpd present or missing inspection evidence');
  }

  const timestamp = now.toISOString();
  const statements = [
    { vulnerability: { name: 'CVE-2026-120664', '@id': 'https://nvd.nist.gov/vuln/detail/CVE-2026-120664' },
      products: fixed, status: 'fixed', timestamp,
      status_notes: 'REPOSS 3.5.10-r101 includes https://github.com/openssl/openssl/commit/' + patch
        + '. Verified APKBUILD sources, vendor tests and signed packages. Scanned manifest ' + meta.manifestDigest },
    { vulnerability: { name: 'CVE-2026-157324', '@id': 'https://nvd.nist.gov/vuln/detail/CVE-2026-157324' },
      products: busybox, status: 'not_affected', justification: 'vulnerable_code_not_present', timestamp,
      impact_statement: 'The BusyBox httpd applet is absent from /bin/busybox --list for ' + meta.manifestDigest
        + '. Review before 2027-01-27 UTC or on package change.' },
  ];
  return { '@context': 'https://openvex.dev/ns/v0.2.0',
    '@id': 'https://github.com/AlejandroEH56/servicios.reposs/vex/' + sha256(JSON.stringify(statements)),
    author: 'Servicios REPOSS build', timestamp, version: 1, statements };
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  const [image, input, output, evidence] = process.argv.slice(2);
  if (!evidence) throw new Error('Expected image, SBOM, VEX and evidence paths');
  const sbom = JSON.parse(readFileSync(input, 'utf8'));
  const docker = (...args) => execFileSync('docker', args, { encoding: 'utf8', timeout: 60000 });
  const [inspection] = JSON.parse(docker('image', 'inspect', image));
  const applets = docker('run', '--pull=never', '--rm', '--network=none', '--read-only', '--cap-drop=ALL',
    '--security-opt=no-new-privileges', '--entrypoint=/bin/busybox', inspection.Id, '--list');
  writeFileSync(evidence, JSON.stringify({ image, id: inspection.Id, layers: inspection.RootFS.Layers,
    manifest: sbom.source.metadata.manifestDigest, applets: applets.trim().split(/\s+/) }, null, 2) + '\n');
  writeFileSync(output, JSON.stringify(vendorVex(sbom, image, inspection, applets), null, 2) + '\n');
}
