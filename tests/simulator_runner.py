#!/usr/bin/env python3
"""
Midtrans Sandbox Payment Simulator Runner via Playwright
Villa Joglo Masayu — Automated Payment Channel Matrix Testing
"""

import sys
import json
from playwright.sync_api import sync_playwright

def simulate(channel, data):
    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True)
        page = browser.new_page()
        page.set_default_timeout(25000)
        
        try:
            ch = channel.lower()
            if ch in ['bca_va', 'bca']:
                va = data.get('va_number')
                page.goto("https://simulator.sandbox.midtrans.com/bca/va/index")
                page.fill('input[name="va_number"]', va)
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                
            elif ch in ['bni_va', 'bni']:
                va = data.get('va_number')
                page.goto("https://simulator.sandbox.midtrans.com/bni/va/index")
                page.fill('input[name="va_number"]', va)
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                
            elif ch in ['bri_va', 'bri']:
                va = data.get('va_number')
                page.goto("https://simulator.sandbox.midtrans.com/openapi/va/index?bank=bri")
                page.fill('input[name="vaNumber"]', va)
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                
            elif ch in ['permata_va', 'permata']:
                va = data.get('va_number')
                page.goto("https://simulator.sandbox.midtrans.com/openapi/va/index?bank=permata")
                page.fill('input[name="vaNumber"]', va)
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                
            elif ch in ['cimb_va', 'cimb']:
                va = data.get('va_number')
                page.goto("https://simulator.sandbox.midtrans.com/openapi/va/index?bank=cimb")
                page.fill('input[name="vaNumber"]', va)
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                
            elif ch in ['mandiri_bill', 'mandiri', 'echannel']:
                biller = data.get('biller_code', '70012')
                bill_key = data.get('bill_key', '')
                page.goto("https://simulator.sandbox.midtrans.com/openapi/va/index?bank=mandiri")
                page.fill('input[name="billerCode"]', biller)
                page.fill('input[name="billKey"]', bill_key)
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                
            elif ch in ['alfamart']:
                code = data.get('payment_code', '')
                page.goto("https://simulator.sandbox.midtrans.com/alfamart/index")
                page.fill('input[name="payment_code"]', code)
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                
            elif ch in ['indomaret']:
                code = data.get('payment_code', '')
                merchant_id = data.get('merchant_id', '')
                page.goto("https://simulator.sandbox.midtrans.com/indomaret/phoenix/index")
                page.fill('input[name="payment_code"]', code)
                page.fill('input[name="product_code"]', merchant_id)
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                
            elif ch in ['qris']:
                qr_url = data.get('qr_url', '')
                page.goto("https://simulator.sandbox.midtrans.com/v2/qris/index")
                page.fill('input[name="qrCodeUrl"]', qr_url)
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                
            elif ch in ['gopay']:
                deeplink = data.get('deeplink', '')
                page.goto(deeplink)
                page.wait_for_selector('input[type="submit"]')
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                
            elif ch in ['shopeepay']:
                deeplink = data.get('deeplink', '')
                page.goto(deeplink)
                page.wait_for_selector('input[name="pin"]')
                page.fill('input[name="pin"]', '123456')
                page.click('input[type="submit"]')
                page.wait_for_load_state("networkidle")
                
            else:
                return {"ok": False, "error": f"Kanal tidak dikenal: {channel}"}
                
            return {"ok": True}
        except Exception as e:
            return {"ok": False, "error": str(e)}
        finally:
            browser.close()

if __name__ == "__main__":
    if len(sys.argv) < 3:
        print(json.dumps({"ok": False, "error": "Argumen tidak lengkap"}))
        sys.exit(1)
        
    channel = sys.argv[1]
    raw_data = sys.argv[2]
    try:
        import base64
        if not raw_data.strip().startswith('{'):
            raw_data = base64.b64decode(raw_data).decode('utf-8')
        data = json.loads(raw_data)
    except Exception as e:
        print(json.dumps({"ok": False, "error": f"JSON invalid: {e}"}))
        sys.exit(1)
        
    res = simulate(channel, data)
    print(json.dumps(res))
