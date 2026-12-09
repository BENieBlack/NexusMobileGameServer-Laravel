<?php

namespace Tests\Unit\PHPStan;

use App\PHPStan\Rules\NoDirectDatabaseWriteInDomainRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\Fixtures\PHPStan\Domain\Sample\Support\AllowedByList;

/**
 * @extends RuleTestCase<NoDirectDatabaseWriteInDomainRule>
 */
class NoDirectDatabaseWriteInDomainRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        // 許可リストは、フィクスチャのクラスだけを許す形に差し替える
        return new NoDirectDatabaseWriteInDomainRule(self::createReflectionProvider(), [AllowedByList::class => 'テスト用']);
    }

    public function test_reports_direct_writes_in_use_cases(): void
    {
        $this->analyse([__DIR__.'/../../Fixtures/PHPStan/Domain/Sample/UseCases/DirectWriteInUseCase.php'], [
            [$this->message('DB::table()'), 12],
            [$this->message('->update()'), 12],
            [$this->message('DB::connection()'), 13],
            [$this->message('->statement()'), 13],
            [$this->message('DB::transaction()'), 14],
            [$this->message('Tests\Fixtures\PHPStan\Domain\Sample\UseCases\SampleWriteModel::insert()'), 15],
            [$this->message('->update()'), 16],
            [$this->message('->increment()'), 17],
            [$this->message('->delete()'), 18],
        ]);
    }

    public function test_allow_list_exempts_only_listed_classes(): void
    {
        $this->analyse([__DIR__.'/../../Fixtures/PHPStan/Domain/Sample/Support/AllowedByList.php'], [
            // AllowedByList（許可リスト）は報告されず、NotAllowed だけ報告される
            [$this->message('DB::connection()'), 19],
            [$this->message('->increment()'), 19],
        ]);
    }

    public function test_default_allow_list_has_reasons(): void
    {
        foreach (NoDirectDatabaseWriteInDomainRule::ALLOWED_CLASSES as $class => $reason) {
            $this->assertNotSame('', trim($reason), $class.' の理由が空');
        }
    }

    private function message(string $call): string
    {
        return sprintf(
            'UseCase / Service / Support から直接書き込み（%s）をしないでください。'.PHP_EOL.
            'Repository 経由（setModel() など）にしてください。どうしても必要なら、'.PHP_EOL.
            'NoDirectDatabaseWriteInDomainRule::ALLOWED_CLASSES に理由つきで足してください（設計 7.3）。',
            $call
        );
    }
}
