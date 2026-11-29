<?php

namespace Tests\Unit;

use App\Domain\Collections\Billers\AzampayBillPayAuth;
use PHPUnit\Framework\TestCase;

class AzampayBillPayAuthTest extends TestCase
{
    /** Sample secret printed in Azampay's schema (Bill Pay API examples). Not a real credential. */
    private const SECRET = 'TRlWYMsr0GQU15REn6KRVn2DDv55MMW9VjLfpQn9RVg6m8QaCGNfY9IuGy6sCB1';

    private function auth(): AzampayBillPayAuth
    {
        return new AzampayBillPayAuth(self::SECRET, 'azampay-user', 30);
    }

    private function jwt(array $claims, string $secret = self::SECRET, string $alg = 'HS256'): string
    {
        $head = AzampayBillPayAuth::base64UrlEncode(json_encode(['alg' => $alg, 'typ' => 'JWT']));
        $body = AzampayBillPayAuth::base64UrlEncode(json_encode($claims));

        return "{$head}.{$body}.".AzampayBillPayAuth::base64UrlEncode(hash_hmac('sha256', "{$head}.{$body}", $secret, true));
    }

    public function test_both_worked_examples_from_the_schema(): void
    {
        $lookup = '{"BillIdentifier":"123456789","Currency":"TZS","Language":"en","Country":"Tanzania","TimeStamp":"2024-06-12T10:20:30Z","AdditionalProperties":{"key1":"value1","key2":"value2","property1":"string","property2":"string"},"BillType":"Electricity"}';
        $payment = '{"BillIdentifier":"123456789","Currency":"TZS","Language":"en","Country":"Tanzania","TimeStamp":"2024-06-12T10:20:30Z","AdditionalProperties":{"key1":"value1","key2":"value2"},"BillType":"Electricity"}';

        $this->assertSame('fe6173685ce463cc966f6fce41fd59a92f181d1d7e63b8a17a3e42e41e381cbd', hash('sha256', $lookup));
        $this->assertSame('711bd3c3e54488523683182aa01c8a83544e45b7ba2c45652e039bf830e5daf2', $this->auth()->hash($lookup));
        $this->assertSame('9e6c0c62bdbacc4aef78b422dcd142e2f1bf82b0afbe2224be627a0761ee5825', hash('sha256', $payment));
        $this->assertSame('ca3f49b2ee7740bf68062445ee7027d33baa4dbb0e456cdc7534ddd34bf19fb1', $this->auth()->hash($payment));
    }

    public function test_hash_uses_the_data_text_as_sent_even_when_pretty_printed(): void
    {
        $body = "{\n  \"Data\": {\n    \"BillIdentifier\": \"123456789\",\n    \"Currency\": \"TZS\",\n    \"Language\": \"en\",\n    \"Country\": \"Tanzania\",\n    \"TimeStamp\": \"2024-06-12T10:20:30Z\",\n    \"AdditionalProperties\": {\"key1\": \"value1\", \"key2\": \"value2\"},\n    \"BillType\": \"Electricity\"\n  },\n  \"Hash\": \"CA3F49B2EE7740BF68062445EE7027D33BAA4DBB0E456CDC7534DDD34BF19FB1\"\n}";

        $this->assertTrue($this->auth()->hashMatches($body, json_decode($body, true)['Hash']));
        $this->assertFalse($this->auth()->hashMatches(str_replace('123456789', '123456780', $body), json_decode($body, true)['Hash']));
        $this->assertFalse($this->auth()->hashMatches($body, null));
    }

    public function test_raw_member_keeps_spaces_inside_strings_and_skips_other_members(): void
    {
        $json = '{"Hash":"x","Other":{"Data":[1,2]},"Data":{"PaymentDesc":"School fees , term 1","Amount":100.50}}';

        $this->assertSame('{"PaymentDesc":"School fees , term 1","Amount":100.50}', AzampayBillPayAuth::rawMember($json, 'Data'));
        $this->assertSame('{"a":"b c","d":[1,2]}', AzampayBillPayAuth::minify("{ \"a\" : \"b c\",\n \"d\": [1, 2] }"));
        $this->assertNull(AzampayBillPayAuth::rawMember('[1]', 'Data'));
    }

    public function test_token_checks(): void
    {
        $now = 1_800_000_000;
        $good = ['userId' => 'azampay-user', 'iat' => $now - 10, 'exp' => $now + 110];

        $this->assertNull($this->auth()->tokenProblem($this->jwt($good), $now));
        $this->assertSame('bad signature', $this->auth()->tokenProblem($this->jwt($good, 'other-secret'), $now));
        $this->assertSame('wrong algorithm', $this->auth()->tokenProblem($this->jwt($good, alg: 'none'), $now));
        $this->assertSame('wrong userId', $this->auth()->tokenProblem($this->jwt(['userId' => 'someone'] + $good), $now));
        $this->assertSame('expired', $this->auth()->tokenProblem($this->jwt(['iat' => $now - 200, 'exp' => $now - 80] + $good), $now));
        $this->assertSame('older than 120 seconds', $this->auth()->tokenProblem($this->jwt(['iat' => $now - 10, 'exp' => $now + 3600] + $good), $now));
        $this->assertSame('missing iat or exp', $this->auth()->tokenProblem($this->jwt(['userId' => 'azampay-user']), $now));
        $this->assertSame('malformed token', $this->auth()->tokenProblem('not-a-jwt', $now));
        $this->assertSame('malformed token', $this->auth()->tokenProblem(null, $now));
    }
}
