'use strict';
const fs=require('fs'),path=require('path'),vm=require('vm');
const sourcePath=path.join(__dirname,'..','public','assets','vendor','qrcodegen.min.js');
const source=fs.readFileSync(sourcePath,'utf8'),context=vm.createContext({});
vm.runInContext(source,context,{filename:sourcePath});
if(!context.qrgen||!context.qrgen.QrCode||!context.qrgen.QrCode.Ecc)throw new Error('vendored QR generator did not expose the expected browser API');
const payloads=[
  '412222222222222222222222222222222222222222',
  'bitcoin:bc1qexampleaddress0000000000000000000000000?amount=0.00010000',
  'ethereum:0x2222222222222222222222222222222222222222@1?value=1000000000000000000',
  'solana:11111111111111111111111111111111?amount=0.01'
];
for(const payload of payloads){
  const qr=context.qrgen.QrCode.encodeText(payload,context.qrgen.QrCode.Ecc.MEDIUM);
  if(!Number.isInteger(qr.size)||qr.size<21||qr.size>177)throw new Error('invalid QR size for payload: '+payload);
  if(!qr.getModule(3,3)||!qr.getModule(qr.size-4,3)||!qr.getModule(3,qr.size-4))throw new Error('finder patterns were not rendered for payload: '+payload);
  let dark=0;for(let y=0;y<qr.size;y+=1)for(let x=0;x<qr.size;x+=1)if(qr.getModule(x,y))dark+=1;
  const ratio=dark/(qr.size*qr.size);if(ratio<.2||ratio>.8)throw new Error('implausible QR module density for payload: '+payload);
}
console.log('PASS  vendored QR generator encodes TRON, Bitcoin, EVM and Solana payment payloads locally');
