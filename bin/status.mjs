// One source for the state of the roadmap packages: docs/status.json.
//   node bin/status.mjs            print the compact progress block
//   node bin/status.mjs --check    fail unless docs/status.json is valid, lists exactly
//                                  the packages of docs/ROADMAP.md, and docs/STATUS.md
//                                  is the page generated from it
//   node bin/status.mjs --write    write docs/STATUS.md
import { readFileSync, writeFileSync } from 'node:fs';

const root = new URL('../', import.meta.url);
const read = file => readFileSync(new URL(file, root), 'utf8');

const STAGES = ['offen', 'auf_main', 'gegengeprueft', 'testseite'];
const STAGE_LABEL = {
  offen: 'offen',
  auf_main: 'auf `main`',
  gegengeprueft: 'gegengeprüft',
  testseite: 'auf der Testseite bestätigt',
};

function load() {
  const status = JSON.parse(read('docs/status.json'));
  const problems = [];
  if (status.schema !== 'uop-status-v1') problems.push('unexpected schema');
  if (!/^\d{4}-\d{2}-\d{2}$/.test(status.stand ?? '')) problems.push('stand is not a date (YYYY-MM-DD)');
  const seen = new Set();
  for (const version of status.versionen ?? []) {
    const prefix = version.version.replace(/\.0$/, '') + '-';
    for (const paket of version.pakete ?? []) {
      if (seen.has(paket.id)) problems.push(`${paket.id}: listed twice`);
      seen.add(paket.id);
      if (!paket.id.startsWith(prefix)) problems.push(`${paket.id}: does not belong to ${version.version}`);
      if (!STAGES.includes(paket.stufe)) problems.push(`${paket.id}: unknown stage ${paket.stufe}`);
      if (paket.stufe !== 'offen' && !paket.beleg) problems.push(`${paket.id}: stage ${paket.stufe} without evidence`);
    }
    // A version counts as accepted only when every package reached the last stage. The
    // roadmap (6.3) allows an exception only by a named decision with a reason: each one
    // is listed by package, and the package must at least have passed its second review.
    const acceptance = version.abnahme;
    const exceptions = acceptance?.ausnahmen ?? {};
    if (version.abgenommen) {
      if (!/^\d{4}-\d{2}-\d{2}$/.test(acceptance?.datum ?? '')) problems.push(`${version.version}: accepted without a date`);
      for (const paket of version.pakete ?? []) {
        if (paket.stufe === 'testseite') continue;
        if (paket.stufe !== 'gegengeprueft' || !exceptions[paket.id]) {
          problems.push(`${version.version}: marked accepted although ${paket.id} is not confirmed on the test site`);
        }
      }
    } else if (acceptance) {
      problems.push(`${version.version}: has acceptance details but is not marked accepted`);
    }
    for (const id of Object.keys(exceptions)) {
      const paket = (version.pakete ?? []).find(entry => entry.id === id);
      if (!paket || paket.stufe === 'testseite') problems.push(`${version.version}: exception for ${id} is not needed`);
    }
    const site = version.testseite;
    if (site && !(Number.isInteger(site.bestaetigt) && Number.isInteger(site.punkte) && site.bestaetigt <= site.punkte)) {
      problems.push(`${version.version}: test site check counts are invalid`);
    }
  }
  // The roadmap names every package once in the first column of a table.
  const planned = new Set([...read('docs/ROADMAP.md').matchAll(/^\| (0\.\d-[A-Z]) \|/gm)].map(match => match[1]));
  for (const id of planned) if (!seen.has(id)) problems.push(`${id}: in the roadmap but not in docs/status.json`);
  for (const id of seen) if (!planned.has(id)) problems.push(`${id}: in docs/status.json but not in the roadmap`);
  if (problems.length) throw new Error(problems.join('\n'));
  return status;
}

const date = iso => iso.split('-').reverse().join('.');
const cell = text => String(text ?? '').replaceAll('|', '\\|');
const atLeast = (pakete, stage) => pakete.filter(paket => STAGES.indexOf(paket.stufe) >= STAGES.indexOf(stage)).length;

function counts(status) {
  return status.versionen.map(version => ({
    version,
    total: version.pakete.length,
    main: atLeast(version.pakete, 'auf_main'),
    reviewed: atLeast(version.pakete, 'gegengeprueft'),
    site: atLeast(version.pakete, 'testseite'),
  }));
}

function cockpit(status) {
  const rows = counts(status);
  const sum = key => rows.reduce((total, row) => total + row[key], 0);
  const current = rows.find(row => !row.version.abgenommen) ?? rows.at(-1);
  const accepted = rows.filter(row => row.version.abgenommen).length;
  const gates = status.freigabe.pruefungen;
  const lines = [
    `**V1-Fortschrittscockpit, Stand ${date(status.stand)}**`,
    `- Versionen abgenommen: ${accepted} von ${rows.length} vor 1.0.0. In Arbeit: ${current.version.version} „${current.version.name}“.`,
    `- Pakete von ${current.version.version}: ${current.main} von ${current.total} auf \`main\`, ${current.reviewed} gegengeprüft, ${current.site} auf der Testseite bestätigt.`,
  ];
  if (current.version.testseite) {
    lines.push(`- Prüfung von ${current.version.version} auf der Testseite: ${current.version.testseite.bestaetigt} von ${current.version.testseite.punkte} Punkten bestätigt.`);
  }
  lines.push(
    `- Alle Pakete bis 1.0.0: ${sum('main')} von ${sum('total')} auf \`main\`, ${sum('reviewed')} gegengeprüft, ${sum('site')} auf der Testseite bestätigt.`,
    `- Freigabeprüfungen R01–R19: ${gates.filter(gate => gate.stand === 'bestanden').length} von ${gates.length} bestanden.`,
    `- Auf der Testseite aktiv: ${status.testseite.aktiv}.`,
    `- Blocker: ${status.blocker.join(' ')}`,
    `- Nächster Schritt: ${status.naechster_schritt}`,
  );
  return lines.join('\n');
}

function page(status) {
  const out = [
    '# Status',
    '',
    '<!-- Erzeugt aus docs/status.json mit: node bin/status.mjs --write. Nicht von Hand ändern. -->',
    '',
    `**Stand:** ${date(status.stand)}. Plan: [Roadmap](ROADMAP.md). Entscheidungen: [ENTSCHEIDUNGEN.md](ENTSCHEIDUNGEN.md). Quelle dieser Seite: [\`status.json\`](status.json).`,
    '',
    'Jedes Paket der Roadmap durchläuft vier Stufen: *offen*, *auf `main`* (Pull Request gemergt, CI grün), *gegengeprüft* (unabhängige Zweitprüfung ohne hohen Befund), *auf der Testseite bestätigt*. Eine Version ist fertig, wenn alle ihre Pakete die letzte Stufe haben und der Betreiber sie abgenommen hat. Eine Ausnahme für ein Paket gibt es nur mit einer Entscheidung des Betreibers; sie steht mit Begründung bei der Version. Einen Gesamtprozentsatz gibt es nicht.',
    '',
    '## Kurzfassung',
    '',
    cockpit(status),
    '',
    '## Überblick',
    '',
    '| Version | Name | Pakete | auf `main` | gegengeprüft | auf der Testseite bestätigt | abgenommen |',
    '|---|---|---|---|---|---|---|',
  ];
  for (const row of counts(status)) {
    out.push(`| ${row.version.version} | ${cell(row.version.name)} | ${row.total} | ${row.main} | ${row.reviewed} | ${row.site} | ${row.version.abgenommen ? 'ja' : 'nein'} |`);
  }
  for (const version of status.versionen) {
    out.push('', `## ${version.version} – ${version.name}`, '');
    if (version.release) out.push(`Release: ${version.release}.`, '');
    if (version.abgenommen) {
      const exceptions = Object.entries(version.abnahme.ausnahmen ?? {}).map(([id, reason]) => `${id} (${reason})`);
      out.push(`**Vom Betreiber abgenommen am ${date(version.abnahme.datum)}.**${exceptions.length ? ` Ohne Bestätigung auf der Testseite: ${exceptions.join('; ')}.` : ''}`, '');
    }
    out.push('| Paket | Inhalt | Stufe | Beleg | Anmerkung |', '|---|---|---|---|---|');
    for (const paket of version.pakete) {
      out.push(`| ${paket.id} | ${cell(paket.titel)} | ${STAGE_LABEL[paket.stufe]} | ${cell(paket.beleg)} | ${cell(paket.anmerkung)} |`);
    }
    if (version.zweitpruefung) out.push('', `**Zweitprüfung:** ${version.zweitpruefung}.`);
    if (version.testseite) {
      const site = version.testseite;
      const parts = [`**Prüfung auf der Testseite:** ${site.bestaetigt} von ${site.punkte} Punkten bestätigt.`];
      if (site.offen) parts.push(`Offen: ${site.offen}`);
      if (site.anmerkung) parts.push(site.anmerkung);
      if (site.beleg) parts.push(`Beleg: [Abnahmebericht](${site.beleg.replace(/^docs\//, '')}).`);
      out.push('', parts.join(' '));
    }
    if (version.pruefungen) {
      out.push('', '| Prüfung der Version | Stand | Beleg |', '|---|---|---|');
      for (const check of version.pruefungen) out.push(`| ${check.id} | ${cell(check.stand)} | ${cell(check.beleg)} |`);
    }
  }
  out.push('', '## Freigabe von 1.0.0', '', '| Schritt | erledigt |', '|---|---|');
  for (const step of status.freigabe.schritte) out.push(`| ${cell(step.titel)} | ${step.erledigt ? 'ja' : 'nein'} |`);
  out.push('', 'Die Freigabeprüfungen entsprechen der Roadmap, Abschnitt 6.3. Eine Prüfung gilt erst als bestanden, wenn sie für den Stand gilt, der freigegeben werden soll.', '', '| Nr. | Prüfung | Wann | Stand |', '|---|---|---|---|');
  for (const gate of status.freigabe.pruefungen) out.push(`| ${gate.id} | ${cell(gate.titel)} | ${cell(gate.wann)} | ${cell(gate.stand)} |`);
  out.push('', '## Blocker', '');
  for (const blocker of status.blocker) out.push(`- ${blocker}`);
  out.push('', '## Nächster Schritt', '', status.naechster_schritt, '');
  return out.join('\n');
}

const [mode] = process.argv.slice(2);
try {
  const status = load();
  if (mode === '--write') {
    writeFileSync(new URL('docs/STATUS.md', root), page(status));
  } else if (mode === '--check') {
    if (read('docs/STATUS.md') !== page(status)) throw new Error('docs/STATUS.md is not the page generated from docs/status.json. Run: node bin/status.mjs --write');
  } else if (mode === undefined) {
    console.log(cockpit(status));
  } else {
    throw new Error(`Unknown option ${mode}`);
  }
} catch (error) {
  console.error(error.message);
  process.exit(1);
}
