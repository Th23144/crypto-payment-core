#!/usr/bin/env python3
import pathlib, re, sqlite3, tempfile

root = pathlib.Path(__file__).resolve().parents[2]
source = (root / 'runtime/src/Database/SqliteDatabase.php').read_text(encoding='utf-8')
m = re.search(r"\$sql\s*=\s*<<<'SQL'\n(.*?)\nSQL;", source, re.S)
if not m:
    raise SystemExit('FAIL  could not extract SQLite schema from SqliteDatabase.php')
schema = m.group(1)
passed = 0

def ok(cond, name):
    global passed
    if not cond:
        raise AssertionError(name)
    passed += 1
    print(f'PASS  {name}')

with tempfile.TemporaryDirectory(prefix='cpc-sqlite-shadow-') as td:
    path = pathlib.Path(td) / 'db.sqlite'
    db = sqlite3.connect(path)
    db.executescript(schema)
    ok(db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name='payments'").fetchone() is not None, 'schema creates payments table')
    ok(db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name='outbox_events'").fetchone() is not None, 'schema creates durable outbox table')
    ok(db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name='checkout_sessions'").fetchone() is not None, 'schema creates checkout sessions table')
    ok(db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name='receiving_address_derivations'").fetchone() is not None, 'schema creates watch-only derivation cursor table')
    db.execute("INSERT INTO receiving_addresses(address_id,chain_code,asset_code,network_code,address,status,created_at) VALUES ('addr_main','TRON','USDT','mainnet','same-address','available','2026-09-21T20:00:00+00:00')")
    db.execute("INSERT INTO receiving_addresses(address_id,chain_code,asset_code,network_code,address,status,created_at) VALUES ('addr_other','TRON','USDT','historical-network','same-address','available','2026-09-21T20:00:00+00:00')")
    network_duplicate_blocked = False
    try:
        db.execute("INSERT INTO receiving_addresses(address_id,chain_code,asset_code,network_code,address,status,created_at) VALUES ('addr_dup','TRON','USDT','mainnet','same-address','available','2026-09-21T20:00:00+00:00')")
    except sqlite3.IntegrityError:
        network_duplicate_blocked = True
    ok(network_duplicate_blocked, 'receiving-address uniqueness is chain + asset + network + address')
    payment = ('pay_py','order_py','inv_py','TRON','USDT',6,None,'12500000','412222222222222222222222222222222222222222','USD','12.50','2026-09-21T20:00:00+00:00','waiting_payment',None,None,None,None,None,'2026-09-21T20:00:00+00:00')
    db.execute('INSERT INTO payments(payment_id,external_reference,invoice_id,chain_code,token_code,token_decimals,asset_fingerprint,expected_amount_raw,receiver_address,fiat_currency,fiat_amount,created_at,status,transaction_hash,paid_amount_raw,paid_at,confirmed_at,failure_code,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', payment)
    db.execute("INSERT INTO idempotency_keys VALUES ('idem-py','hash','pay_py','2026-09-21T20:00:00+00:00')")
    db.execute("INSERT INTO outbox_events(event_name,payload_json,occurred_at) VALUES ('payment.created','{}','2026-09-21T20:00:00+00:00')")
    db.commit(); db.close()
    db = sqlite3.connect(path)
    ok(db.execute("SELECT status FROM payments WHERE payment_id='pay_py'").fetchone()[0] == 'waiting_payment', 'SQLite file persists payment across reconnect')
    db.execute("INSERT INTO checkout_sessions VALUES ('checkout_aaaaaaaaaaaaaaaaaaaaaaaa','abcdefghijklmnopqrstuvwxABCDEFGH','checkout-py','hash','pay_py','Store',NULL,NULL,'2026-09-21T20:00:00+00:00','2026-09-21T20:15:00+00:00')")
    db.commit()
    ok(db.execute("SELECT payment_id FROM checkout_sessions WHERE session_id='checkout_aaaaaaaaaaaaaaaaaaaaaaaa'").fetchone()[0] == 'pay_py', 'checkout session persists in SQLite shadow runtime')
    tx = ('TRON','a'*64,'pay_py','inv_py','USDT',6,'12500000','41'+'11'*20,'41'+'22'*20,123,'2026-09-21T20:01:00+00:00','{}','2026-09-21T20:01:00+00:00')
    db.execute('INSERT INTO transactions VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', tx); db.commit()
    duplicate_blocked = False
    try:
        other = list(tx); other[2] = 'pay_other'; other[3] = 'inv_other'
        db.execute('INSERT INTO transactions VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', other); db.commit()
    except sqlite3.IntegrityError:
        duplicate_blocked = True; db.rollback()
    ok(duplicate_blocked, 'chain + transaction hash unique constraint blocks replay')
    db.execute('BEGIN')
    db.execute("INSERT INTO payments(payment_id,external_reference,invoice_id,chain_code,token_code,token_decimals,asset_fingerprint,expected_amount_raw,receiver_address,fiat_currency,fiat_amount,created_at,status,transaction_hash,paid_amount_raw,paid_at,confirmed_at,failure_code,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)", ('pay_rb','order_rb','inv_rb','TRON','USDT',6,None,'1000000','41'+'33'*20,'USD','1.00','2026-09-21T20:00:00+00:00','waiting_payment',None,None,None,None,None,'2026-09-21T20:00:00+00:00'))
    db.execute("INSERT INTO outbox_events(event_name,payload_json,occurred_at) VALUES ('payment.created','{}','2026-09-21T20:00:00+00:00')")
    db.rollback()
    ok(db.execute("SELECT COUNT(*) FROM payments WHERE payment_id='pay_rb'").fetchone()[0] == 0, 'SQLite transaction rollback removes partial payment write')
    ok(db.execute("SELECT COUNT(*) FROM outbox_events").fetchone()[0] == 1, 'SQLite rollback also removes paired outbox write')
    db.close()

print(f'\n{passed} passed, 0 failed')
