document.addEventListener('click', function(e){
  const btn = e.target.closest('.sf-copy-btn');
  if(!btn) return;
  const id = btn.getAttribute('data-copy-target');
  const el = document.getElementById(id);
  if(!el) return;
  const text = el.textContent.trim();
  navigator.clipboard.writeText(text).then(function(){
    const old = btn.textContent;
    btn.textContent = 'Copied';
    setTimeout(function(){ btn.textContent = old; }, 1200);
  });
});
