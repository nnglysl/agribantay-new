import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import crypto from 'node:crypto';

const source = fs.readFileSync(new URL('../AGB_Esp32_Monitoring_System.ino', import.meta.url), 'utf8');
const withoutLogs = function withoutLogs(s){
 s=s.replace(/Serial\.write\(modem\.read\(\)\);/g,'modem.read();');
 let out='',i=0;
 while(i<s.length){
  if(s.startsWith('//',i)){i=s.indexOf('\n',i);if(i<0)break;continue;}
  if(s.startsWith('/*',i)){i=s.indexOf('*/',i+2)+2;continue;}
  const m=s.slice(i).match(/^Serial\.(?:println|print|write|begin)\s*\(/);
  if(m){let n=i+m[0].length,depth=1,quote='';for(;n<s.length&&depth;n++){let c=s[n];if(quote){if(c==='\\')n++;else if(c===quote)quote='';}else if(c==='"'||c==="'")quote=c;else if(c==='(')depth++;else if(c===')')depth--;}while(/\s/.test(s[n]))n++;if(s[n]===';')n++;i=n;continue;}
  const c=s[i];if(c==='"'||c==="'"){const q=c;out+=c;i++;for(;i<s.length;i++){out+=s[i];if(s[i]==='\\'){out+=s[++i];continue;}if(s[i]===q){i++;break;}}continue;}
  if(!/\s/.test(c))out+=c;i++;
 }
 return out;
};

test('all non-logging firmware behavior matches the approved HTTP firmware', () => {
  assert.equal(crypto.createHash('sha256').update(withoutLogs(source)).digest('hex'), 'c9f0fe5e10a886ec8e211767f995b076cae06e02421415416b4e7170639c3230');
});

test('debug console excludes keys, JSON bodies, modem bytes, arbitrary commands and responses', () => {
  assert.doesNotMatch(source, /Serial\.write\s*\(/);
  const identifiersOnly = source.replace(/"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'/g, '"literal"');
  assert.doesNotMatch(identifiersOnly, /Serial\.(?:print|println)\s*\([^;]*(?:DEVICE_KEY|API_URL|\bresponse\b|\bcommand\b|\bdataCommand\b)/s);
  assert.doesNotMatch(source, /Serial\.(?:print|println)\s*\(\s*json\s*\)/);
  assert.match(source, /Serial\.println\([^;]*String\(json\.length\(\)\)/s);
  assert.match(source, /Serial\.println\([^;]*HTTP POST SUCCESS - 200 OK/s);
  assert.match(source, /Serial\.println\([^;]*HTTP POST SUCCESS - 201 Created/s);
  assert.match(source, /modem\.print\(json\)/);
});
