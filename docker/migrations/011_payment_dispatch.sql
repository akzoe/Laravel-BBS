-- NULL preserves uncertainty for every historical receipt.
ALTER TABLE live_payment_receipts ADD COLUMN dispatch_state VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL, ALGORITHM=INPLACE, LOCK=NONE;
