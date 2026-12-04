-- The number in the email Paystack is given for each payment (s<shop>-<number>@nexapos.cc, see PaystackClient::customerEmail):
-- handed out one at a time per shop, so no two payments ever share an address - also when two tills start one at the same
-- moment, or a prompt that failed is sent again (owner, 2026-12-05: never the customer's phone number, a unique number on
-- every transaction).
CREATE TABLE IF NOT EXISTS shop_payment_numbers (
    shop_id INT PRIMARY KEY,
    last_number INT NOT NULL DEFAULT 0
);
