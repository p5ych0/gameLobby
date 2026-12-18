<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use InvalidArgumentException;
use P5ych0\CardGames\Table\FundingTerms;
use P5ych0\CardGames\Table\StartPolicy;
use P5ych0\CardGames\Table\TableConfig;
use P5ych0\CardGames\Table\TableMode;
use P5ych0\CardGames\Table\TableRules;
use P5ych0\GameLobby\Engine\ValidatedSpec;

final readonly class CardConfiguration
{
    public function __construct(private CardSchema $schema, private TableRules $rules, private CardFields $fields = new CardFields())
    {
    }

    public function table(ValidatedSpec $terms): TableConfig
    {
        $spec = $terms->spec;
        $mode = TableMode::from($spec->fields['mode']);
        $funding = $this->funding($mode, $spec->fields);
        $options = $this->fields->options($this->schema->definition($spec->profileId), $spec->fields);

        return $this->rules->normalize(new TableConfig($spec->profileId, $spec->fields['players'], $funding, $options,
            startPolicy: StartPolicy::Owner, allowedShuffles: ['uniform'], entryRequirements: $terms->requirements));
    }

    private function funding(TableMode $mode, array $fields): FundingTerms
    {
        $amount = $fields['buyInChips'] ?? 0;
        $policy = $fields['stackPolicy'] ?? 'fixed_stack';
        if (is_array($amount) !== ($policy === 'individual_buy_in')) {
            throw new InvalidArgumentException('Individual buy-ins require an interval; fixed stacks require one amount.');
        }

        return is_array($amount) ? new FundingTerms($mode, $amount['min'], $policy, $amount['max']) : new FundingTerms($mode, $amount, $policy);
    }
}
