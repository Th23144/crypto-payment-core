(() => {
  'use strict';

  const safeStandardWalletUri=(request)=>{
    if(!request||request.payable!==true||typeof request.wallet_uri!=='string'||request.wallet_uri==='')return null;
    const schemes={
      'BIP-321':'bitcoin:',
      'ERC-681':'ethereum:',
      'Solana Pay':'solana:'
    };
    const prefix=schemes[request.uri_standard]||null;
    return prefix!==null&&request.wallet_uri.startsWith(prefix)?request.wallet_uri:null;
  };

  const normalizeWalletLaunches=(request)=>{
    if(!request||request.payable!==true||!Array.isArray(request.wallet_launches))return [];
    const out=[];
    for(const item of request.wallet_launches.slice(0,4)){
      if(!item||item.id!=='trust_wallet'||item.label!=='Trust Wallet'||item.mode!=='vendor_deeplink'||typeof item.url!=='string')continue;
      let url;
      try{url=new URL(item.url)}catch(_){continue}
      if(
        url.protocol!=='https:'
        ||url.hostname!=='link.trustwallet.com'
        ||url.pathname!=='/send'
        ||url.username!==''||url.password!==''||url.port!==''||url.hash!==''
      )continue;
      const allowed=new Set(['asset','address','amount']);
      if([...url.searchParams.keys()].some((key)=>!allowed.has(key)))continue;
      const asset=url.searchParams.get('asset')||'';
      const address=url.searchParams.get('address')||'';
      const amount=url.searchParams.get('amount')||'';
      if(!/^c\d+(?:_t[^\s]+)?$/.test(asset)||address===''||address.length>200||!/^(?:0|[1-9]\d*)(?:\.\d+)?$/.test(amount))continue;
      out.push({id:'trust_wallet',label:'Trust Wallet',mode:'vendor_deeplink',url:url.toString()});
    }
    return out;
  };

  if(typeof module!=='undefined'&&module.exports){
    module.exports={safeStandardWalletUri,normalizeWalletLaunches};
  }
  if(typeof document==='undefined')return;

  const byId=(id)=>document.getElementById(id);
  const loadingState=byId('loading-state'),errorState=byId('error-state'),errorMessage=byId('error-message'),content=byId('checkout-content');
  const statusPill=byId('status-pill'),statusTitle=byId('status-title'),statusDetail=byId('status-detail'),checkoutTitle=byId('checkout-title'),checkoutMessage=byId('checkout-message');
  const amountDue=byId('amount-due'),assetValue=byId('asset-value'),networkValue=byId('network-value'),recipientValue=byId('recipient-value'),tokenRow=byId('token-row'),tokenValue=byId('token-value'),countdown=byId('countdown');
  const qrPanel=byId('qr-panel'),qrCode=byId('qr-code'),qrCaption=byId('qr-caption'),openWallet=byId('open-wallet'),walletOptions=byId('wallet-options'),copyAmount=byId('copy-amount'),copyRecipient=byId('copy-recipient'),retryButton=byId('retry-button'),networkWarningText=byId('network-warning-text');
  const parts=window.location.pathname.split('/').filter(Boolean);
  const token=parts.length===2&&parts[0]==='checkout'?parts[1]:'';
  const endpoint=/^[A-Za-z0-9_-]{20,}$/.test(token)?'/public/checkout-sessions/'+encodeURIComponent(token):null;
  let current=null,pollTimer=null,clockTimer=null;

  const stateCopy=(checkoutStatus,paymentStatus,payable)=>{
    if(checkoutStatus==='completed')return['Paid','Payment confirmed','Your payment has been confirmed. No further payment is requested.','success'];
    if(checkoutStatus==='expired'||checkoutStatus==='payment_expired')return['Expired','Payment window expired','Do not send funds using this checkout request.','danger'];
    if(checkoutStatus==='cancelled')return['Cancelled','Payment cancelled','This checkout is no longer payable.','danger'];
    if(checkoutStatus==='manual_review')return['Review','Payment under review','The merchant must review this payment before it can be finalized.','warning'];
    if(checkoutStatus==='late_payment')return['Late','Late payment detected','A payment arrived after the deadline and requires configured late-payment handling.','warning'];
    if(paymentStatus==='partially_paid')return['Partial','Partial payment received','Send only the remaining amount shown on this page.','warning'];
    if(paymentStatus==='verification_failed')return['Check payment','Payment verification failed','Verify the network, asset, recipient, and transaction details before retrying.','warning'];
    if(!payable)return['Unavailable','Payment unavailable','This payment request cannot accept another payment in its current state.','danger'];
    return['Waiting','Waiting for payment','This page refreshes automatically when the payment state changes.','neutral'];
  };

  const setError=(message)=>{loadingState.hidden=true;content.hidden=true;errorState.hidden=false;errorMessage.textContent=message;statusPill.textContent='Unavailable';statusPill.dataset.tone='danger'};
  const setReady=()=>{loadingState.hidden=true;errorState.hidden=true;content.hidden=false};

  const copyText=async(value,button,doneLabel)=>{
    if(!value)return;
    const original=button.textContent;
    try{
      if(navigator.clipboard&&window.isSecureContext){await navigator.clipboard.writeText(value)}
      else{
        const field=document.createElement('textarea');field.value=value;field.setAttribute('readonly','');field.style.position='fixed';field.style.opacity='0';document.body.appendChild(field);field.select();
        if(!document.execCommand('copy'))throw new Error('copy failed');field.remove();
      }
      button.textContent=doneLabel;window.setTimeout(()=>{button.textContent=original},1200);
    }catch(_){button.textContent='Copy failed';window.setTimeout(()=>{button.textContent=original},1600)}
  };

  const renderQr=(payload)=>{
    while(qrCode.firstChild)qrCode.removeChild(qrCode.firstChild);
    if(!payload||!window.qrgen||!window.qrgen.QrCode){qrPanel.hidden=true;return}
    const qr=window.qrgen.QrCode.encodeText(payload,window.qrgen.QrCode.Ecc.MEDIUM),border=4,size=qr.size+border*2,ns='http://www.w3.org/2000/svg';
    qrCode.setAttribute('viewBox','0 0 '+size+' '+size);
    const background=document.createElementNS(ns,'rect');background.setAttribute('width',String(size));background.setAttribute('height',String(size));background.setAttribute('fill','#fff');qrCode.appendChild(background);
    const path=document.createElementNS(ns,'path'),cells=[];
    for(let y=0;y<qr.size;y+=1)for(let x=0;x<qr.size;x+=1)if(qr.getModule(x,y))cells.push('M'+(x+border)+','+(y+border)+'h1v1h-1z');
    path.setAttribute('d',cells.join(''));path.setAttribute('fill','#000');qrCode.appendChild(path);qrPanel.hidden=false;
  };

  const renderWalletLaunches=(request)=>{
    while(walletOptions.firstChild)walletOptions.removeChild(walletOptions.firstChild);
    const launches=normalizeWalletLaunches(request);
    for(const launch of launches){
      const link=document.createElement('a');
      link.className='secondary-button wallet-button';
      link.href=launch.url;
      link.rel='noreferrer noopener';
      link.textContent='Open '+launch.label;
      walletOptions.appendChild(link);
    }
    walletOptions.hidden=launches.length===0;
  };

  const updateCountdown=()=>{
    if(!current)return;
    const expiresAt=Date.parse(current.expires_at||'');
    if(!Number.isFinite(expiresAt)){countdown.textContent='';return}
    const seconds=Math.max(0,Math.floor((expiresAt-Date.now())/1000));
    if(seconds<=0){countdown.textContent='Checkout window reached its deadline';return}
    countdown.textContent='Expires in '+Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0');
  };

  const render=(data)=>{
    current=data;
    const request=data.payment_request||{},payable=request.payable===true,asset=request.asset||'—',network=request.network||request.chain||'—',amount=request.amount||'—',recipient=request.recipient||'',state=stateCopy(data.status,data.payment_status,payable);
    checkoutTitle.textContent=request.label||'Crypto payment';checkoutMessage.textContent=request.message||'';checkoutMessage.hidden=!request.message;
    statusPill.textContent=state[0];statusPill.dataset.tone=state[3];statusTitle.textContent=state[1];statusDetail.textContent=state[2];
    amountDue.textContent=amount+' '+asset;assetValue.textContent=asset;networkValue.textContent=network;recipientValue.textContent=recipient||'—';
    tokenValue.textContent=request.token_identifier||'';tokenRow.hidden=!request.token_identifier;
    networkWarningText.textContent='Send only '+asset+' on '+network+' to the recipient shown here. A different network or token can result in lost funds.';
    copyAmount.disabled=!payable||!request.amount;copyRecipient.disabled=!payable||!recipient;

    const standardUri=safeStandardWalletUri(request);
    if(standardUri!==null){openWallet.href=standardUri;openWallet.hidden=false}else{openWallet.removeAttribute('href');openWallet.hidden=true}
    renderWalletLaunches(request);

    renderQr(payable?request.qr_payload:null);
    qrCaption.textContent=request.qr_mode==='address_only'?'Scan to copy the receiving address; enter the exact amount separately':'Scan with a compatible wallet';
    updateCountdown();setReady();
  };

  const load=async()=>{
    if(!endpoint){setError('The checkout capability URL is invalid.');return}
    try{
      const response=await fetch(endpoint,{method:'GET',cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json'}});
      if(!response.ok){setError(response.status===404?'This checkout session does not exist or is no longer available.':'The payment service returned an error. Retry shortly.');return}
      const payload=await response.json();if(!payload||!payload.data||!payload.data.payment_request)throw new Error('invalid checkout payload');render(payload.data);
    }catch(_){setError('The payment state could not be loaded. Check the connection and retry.')}
  };

  copyAmount.addEventListener('click',()=>{const value=current&&current.payment_request?current.payment_request.amount:'';copyText(value||'',copyAmount,'Amount copied')});
  copyRecipient.addEventListener('click',()=>{const value=current&&current.payment_request?current.payment_request.recipient:'';copyText(value||'',copyRecipient,'Address copied')});
  retryButton.addEventListener('click',load);document.addEventListener('visibilitychange',()=>{if(!document.hidden)load()});
  load();pollTimer=window.setInterval(load,4000);clockTimer=window.setInterval(updateCountdown,1000);
  window.addEventListener('pagehide',()=>{window.clearInterval(pollTimer);window.clearInterval(clockTimer)});
})();
