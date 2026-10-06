'use strict';

const assert=require('assert');
const {safeStandardWalletUri,normalizeWalletLaunches}=require('../public/assets/checkout.js');

const validTrust='https://link.trustwallet.com/send?asset=c195_tTR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t&address=TD5gsCwxykWsLN9aPrq2TAfNjByuZKYp4E&amount=12.5';
const base={payable:true,wallet_launches:[{id:'trust_wallet',label:'Trust Wallet',mode:'vendor_deeplink',url:validTrust}]};

assert.strictEqual(normalizeWalletLaunches(base).length,1);
assert.strictEqual(normalizeWalletLaunches(base)[0].url,validTrust);
assert.deepStrictEqual(normalizeWalletLaunches({...base,payable:false}),[]);
assert.deepStrictEqual(normalizeWalletLaunches({...base,wallet_launches:[{...base.wallet_launches[0],url:'https://evil.example/send?asset=c0&address=x&amount=1'}]}),[]);
assert.deepStrictEqual(normalizeWalletLaunches({...base,wallet_launches:[{...base.wallet_launches[0],url:'http://link.trustwallet.com/send?asset=c0&address=x&amount=1'}]}),[]);
assert.deepStrictEqual(normalizeWalletLaunches({...base,wallet_launches:[{...base.wallet_launches[0],url:'https://link.trustwallet.com/open_url?asset=c0&address=x&amount=1'}]}),[]);

assert.strictEqual(safeStandardWalletUri({payable:true,uri_standard:'ERC-681',wallet_uri:'ethereum:0xabc@1?value=1'}),'ethereum:0xabc@1?value=1');
assert.strictEqual(safeStandardWalletUri({payable:true,uri_standard:'Solana Pay',wallet_uri:'solana:abc?amount=1'}),'solana:abc?amount=1');
assert.strictEqual(safeStandardWalletUri({payable:true,uri_standard:'BIP-321',wallet_uri:'bitcoin:bc1qtest?amount=1'}),'bitcoin:bc1qtest?amount=1');
assert.strictEqual(safeStandardWalletUri({payable:true,uri_standard:'ERC-681',wallet_uri:'javascript:alert(1)'}),null);
assert.strictEqual(safeStandardWalletUri({payable:false,uri_standard:'ERC-681',wallet_uri:'ethereum:0xabc@1?value=1'}),null);

console.log('PASS  browser wallet-launch sanitizer accepts reviewed Trust links and rejects untrusted launch/scheme shapes');
