<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\ContactGuard;
use App\Support\TextGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V151 Sales: word-phone punctuation, email separator, search oracle, split quad, spelled digits, combining mark. */
class V151SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports V151',
            'email' => 'buyer151s@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v151_word_phone_punctuation_and_country_code(): void
    {
        foreach (['01712 boxes, call 345678',
            '01712, call 345678',
            '01712 boxes. Call 345678',
            '01712 - call - 345678',
            '01712 (call) 345678',
            '01712-call-345678',
            '01712_call_345678',
            '01712 | call | 345678',
            '+880 1712 call 345678',
            '880 1712 call 345678',
            '+44 7700 call 900123',
            '(01712) call 345678',
            '01712 call 345,678',
            '01712 call 345/678',
            '1712 call 345678',
            '1712a345678',
            // Decoy chunk diye 15-digit cap par hobe na.
            '01712 call 345678 call 12345'] as $bad) {
            $this->assertTrue(ContactGuard::contains($bad), $bad);
        }
        $this->assertStringContainsString('Hidden',
            ContactGuard::maskText('Note 01712 boxes, call 345678 end'));

        // Sadharon number note ekhono pass.
        foreach (['01712 boxes, 500 kg', '500 kg, 2026 season',
            '1200x800x600', 'Mango 500 kg'] as $ok) {
            $this->assertFalse(ContactGuard::contains($ok), $ok);
        }
    }

    public function test_v151_email_separator_and_bracket_forms(): void
    {
        foreach (['john@gmail=com', 'john@gmail+com',
            'john@gmail&com', 'john@gmail%com', 'john@gmail*com',
            'john@gmail^com', 'john@gmail$com', 'john@gmail•com',
            'john@gmail—com', 'john@gmail[com]', 'john@gmail[.]com',
            'john@[gmail].com', 'john<at>gmail<dot>com',
            '"john smith"@gmail.com', 'john@[192.168.1.1]',
            'john@g mail.com'] as $bad) {
            $this->assertTrue(ContactGuard::contains($bad), $bad);
        }

        foreach (['mango@1200=1300', 'meet@Dhaka city',
            'meet@Dhaka! Tomorrow', 'Price 500 taka, mango 1200',
            'mango@1200,1300'] as $ok) {
            $this->assertFalse(ContactGuard::contains($ok), $ok);
        }
    }

    public function test_v151_search_word_digit_oracle_blocked(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Oracle V151');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Oracle V151');
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => '01712 boxes call 345678',
            'product_name' => 'UniqueFruitV151',
            'email' => 'locked151@example.com',
        ]);
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'Mango Traders V151',
            'product_name' => 'Mango 500',
            'email' => 'mango151@example.com',
        ]);

        $this->actingAs($viewer);
        foreach (['01712 boxes', 'boxes 345678', 'call 345678',
            'call 345', 'gmail=com'] as $term) {
            $this->get('/sales/quotes?q='.urlencode($term))
                ->assertOk()->assertDontSee('UniqueFruitV151');
        }
        // Normal product search ekhono cholbe.
        $this->get('/sales/quotes?q='.urlencode('Mango 500'))
            ->assertOk()->assertSee('Mango 500');
    }

    public function test_v151_split_quad_and_spelled_digits(): void
    {
        // Char fragment + filler, email ar phone duitai.
        $this->assertTrue(ContactGuard::splitContains(
            ['john', 'Pack the mango boxes', '@',
                'Check the seal quality', 'gmail', '.com']));
        $this->assertTrue(ContactGuard::splitContains(
            ['01', 'Pack the mango boxes', '71',
                'Check the seal quality', '23',
                'Keep the cartons dry', '45678']));

        foreach (['01712 three four five six seven eight',
            '01712 345 six seven eight',
            'zero one seven one two three four five six seven eight',
            'শূন্য এক সাত এক দুই তিন চার পাঁচ ছয় সাত আট'] as $bad) {
            $this->assertTrue(ContactGuard::contains($bad), $bad);
        }
        foreach (['01712 three boxes', '500 kg, one season 2026',
            'Pack one box, ship 2026', 'one two three'] as $ok) {
            $this->assertFalse(ContactGuard::contains($ok), $ok);
        }
    }

    public function test_v151_combining_mark_only_note_rejected(): void
    {
        $this->assertTrue(TextGuard::invisibleOnly("\u{0301}\u{0301}"));
        $this->assertFalse(TextGuard::invisibleOnly('ঢাকা থেকে পাঠানো হবে'));
        $this->assertFalse(TextGuard::invisibleOnly('Mango pack'));

        $sales = $this->staff(StaffRole::SalesManager, 'Sales Mark V151');
        $quote = $this->quote(['assigned_to' => $sales->id]);
        $this->actingAs($sales)->post(
            route('quotes.details', $quote), [
                'note' => "\u{0301}\u{0301}",
            ])->assertSessionHas('quote_error');
    }
}
