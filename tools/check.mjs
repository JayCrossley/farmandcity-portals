// Run before every push: node tools/check.mjs
// Checks each portal folder for mistakes the website can't catch by itself, like a typo in the page's code.
import fs from 'node:fs';import path from 'node:path';import vm from 'node:vm';
let bad=0;const say=(p,t)=>{bad++;console.log(`✗ ${p}: ${t}`);};
const walk=d=>fs.readdirSync(d,{withFileTypes:true}).flatMap(e=>e.isDirectory()?walk(path.join(d,e.name)):[path.join(d,e.name)]);
for(const p of fs.readdirSync('.').filter(d=>fs.existsSync(path.join(d,'portal.json')))){
  if(!/^[a-z0-9][a-z0-9-]*$/.test(p))say(p,'folder names can only have small letters, numbers and hyphens');
  const files=walk(p);
  for(const f of files.filter(f=>/\.(geo)?json$/.test(f)))try{JSON.parse(fs.readFileSync(f,'utf8'));}catch(e){say(p,`${f} isn't valid JSON (${e.message})`);}
  for(const f of files)if(fs.statSync(f).size>20e6)say(p,`${f} is over 20 MB`);
  const at=path.join(p,'index.html');if(!fs.existsSync(at)){say(p,'no index.html');continue;}
  const html=fs.readFileSync(at,'utf8');
  if(!/<\/head>/i.test(html)||!/<\/html>/i.test(html))say(p,'index.html needs </head> and </html>');
  const code=[...html.matchAll(/<script(?![^>]*(?:\bsrc=|application\/json))[^>]*>([\s\S]*?)<\/script>/g)].map(m=>m[1]);
  for(const c of code)try{new vm.Script(c);}catch(e){say(p,`the code in index.html has a mistake: ${e.message}`);}
  const wf=path.join(p,'words.json');if(!fs.existsSync(wf)){console.log(`${p}: no words.json, so it has no words page`);continue;}
  const E=JSON.parse(fs.readFileSync(wf,'utf8')).entries,keys=new Set(),labels=new Set(),js=code.join('\n');
  const FILLS=new Set([...js.matchAll(/'([^']+)':\(\)=>/g)].map(m=>m[1]));
  for(const e of E){
    if(!/^[a-z0-9-]+$/.test(e.key||'')||!['line','text','blocks','pairs'].includes(e.kind)||!e.page||!e.label||!e.text)say(p,`words.json: “${e.key}” needs key, page, label, kind (line, text, blocks or pairs) and text`);
    if(keys.has(e.key))say(p,`words.json: “${e.key}” is there twice`);keys.add(e.key);
    const l=`${e.page}: ${e.label}`;if(labels.has(l))say(p,`words.json: the label “${l}” is there twice`);labels.add(l);
    if(/<(?!\/?(b|i|a|p|ul|ol|li)\b|br>)/.test(e.text))say(p,`words.json: “${e.key}” uses HTML other than b, i, a, br, p, ul, ol and li`);
    for(const m of String(e.text).matchAll(/\{([^{}]+)\}/g))if(!FILLS.has(m[1])&&!new RegExp(`['{,]${m[1].replace(/[.*+?^${}()|[\]\\]/g,'\\$&')}'?:`).test(js))say(p,`words.json: nothing in index.html fills in {${m[1]}} (“${e.key}”)`);
  }
  for(const m of js.matchAll(/\b(?:W[TLB]?|lede|hint)\('([a-z0-9-]+)'[,)]/g))if(!keys.has(m[1]))say(p,`index.html asks for the words “${m[1]}”, which words.json doesn't have`);
  console.log(`${p}: ${files.length} files, ${E.length} lines of words`);
}
console.log(bad?`${bad} to fix. Don't push yet.`:'All good.');process.exit(bad?1:0);
