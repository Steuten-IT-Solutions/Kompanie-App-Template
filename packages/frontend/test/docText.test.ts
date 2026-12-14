// Text aus Dateien für die Suche (src/docText.ts): Office-XML, Aufräumen, Formate. PDF liest pdf.js (src/pdfText.ts).
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { strToU8, zipSync } from 'fflate';
import { extractText, fileExt, hasTextFormat, officeText, tidyText, TEXT_MAX, xmlText } from '../src/docText.ts';

test('XML: Absätze und Zellen trennen, Wortteile in mehreren Tags zusammen, Zeichen dekodiert', () => {
  const docx =
    '<w:body><w:p><w:r><w:t>Kassen</w:t></w:r><w:r><w:t xml:space="preserve">prüfer &amp; Vorstand</w:t></w:r></w:p>' +
    '<w:p><w:r><w:t>A</w:t><w:tab/><w:t>B</w:t></w:r></w:p><w:tbl><w:tr><w:tc><w:p><w:r><w:t>1</w:t></w:r></w:p></w:tc></w:tr></w:tbl></w:body>';
  assert.equal(tidyText(xmlText(docx)), 'Kassenprüfer & Vorstand A B 1');
  assert.equal(xmlText('<text:p>&lt;Fahne&gt; &#228;&#xFC; &quot;x&quot; &unbekannt;</text:p>'), '<Fahne> äü "x" &unbekannt;\n');
});

test('Office-Archive: nur die Teile mit Text, Folien in ihrer Reihenfolge', () => {
  const pptx = zipSync({
    'ppt/slides/slide10.xml': strToU8('<p:sld><a:p><a:r><a:t>Zehn</a:t></a:r></a:p></p:sld>'),
    'ppt/slides/slide2.xml': strToU8('<p:sld><a:p><a:r><a:t>Zwei</a:t></a:r></a:p></p:sld>'),
    'ppt/presentation.xml': strToU8('<p:presentation><a:t>nicht</a:t></p:presentation>'),
  });
  assert.equal(tidyText(officeText(pptx, 'pptx')), 'Zwei Zehn');
  const xlsx = zipSync({
    'xl/sharedStrings.xml': strToU8('<sst><si><t>Beitrag</t></si><si><t>Passive</t></si></sst>'),
    'xl/worksheets/sheet1.xml': strToU8('<worksheet><row><c><v>25</v></c><c t="inlineStr"><is><t>Euro</t></is></c></row></worksheet>'),
  });
  assert.equal(tidyText(officeText(xlsx, 'xlsx')), 'Beitrag Passive 25 Euro');
  const odt = zipSync({ 'content.xml': strToU8('<office:text><text:h>Titel</text:h><text:p>Text<text:s/>hier</text:p></office:text>') });
  assert.equal(tidyText(officeText(odt, 'odt')), 'Titel Text hier');
  assert.equal(officeText(odt, 'jpg'), '');
});

test('Aufräumen: Trennung am Zeilenende, Leerraum, Höchstlänge', () => {
  assert.equal(tidyText('Kassen-\nprüfer und Nord-\nSüd   Achse\n\n'), 'Kassenprüfer und Nord- Süd Achse');
  assert.equal(tidyText('a'.repeat(TEXT_MAX + 5)).length, TEXT_MAX);
});

test('Dateien ohne Text oder beschädigte Dateien ergeben leeren Text', async () => {
  const blob = (bytes: Uint8Array) => new Blob([bytes]);
  assert.equal(await extractText(blob(new Uint8Array([0xff, 0xd8, 0xff])), 'jpg'), '');
  assert.equal(await extractText(blob(strToU8('kein zip')), 'docx'), '');
  const docx = zipSync({ 'word/document.xml': strToU8('<w:p><w:r><w:t>Satzung</w:t></w:r></w:p>') });
  assert.equal(await extractText(blob(docx), 'docx'), 'Satzung');
  assert.ok(hasTextFormat('pdf') && hasTextFormat('ods') && !hasTextFormat('doc') && !hasTextFormat('png'));
  assert.equal(fileExt('Satzung 2026.PDF'), 'pdf');
  assert.equal(fileExt('ohne'), '');
});
