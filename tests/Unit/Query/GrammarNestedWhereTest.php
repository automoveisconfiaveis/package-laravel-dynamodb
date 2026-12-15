<?php

namespace AutomoveisConfiaveis\LaravelDynamoDb\Tests\Unit\Query;

use AutomoveisConfiaveis\LaravelDynamoDb\Database\DynamoDb\Eloquent\Model;
use AutomoveisConfiaveis\LaravelDynamoDb\Exceptions\UnsupportedOperationException;
use AutomoveisConfiaveis\LaravelDynamoDb\Tests\TestCase;

/**
 * Grupo where(fn) era descartado em silêncio: a consulta voltava sem o filtro do grupo.
 */
class GrammarNestedWhereTest extends TestCase
{
    private function params($query): array
    {
        $base = $query->getQuery();

        return $base->getGrammar()->compileSelect($base)['params'];
    }

    public function test_grupo_com_or_vira_filter_expression_sem_perder_o_indice(): void
    {
        $params = $this->params(
            NestedWhereSession::where('revenda_id', 577)
                ->whereIn('canal_id', [1, 2])
                ->where(fn ($q) => $q->where('usuario_id', 10)->orWhere('vendedor_id', 10))
                ->where('unread', '>', 0)
        );

        $this->assertSame('revenda_index', $params['IndexName']);
        $this->assertSame('#attr1 = :val1', $params['KeyConditionExpression']);
        $this->assertSame(
            '#attr2 IN (:val2_0, :val2_1) AND (#attr3 = :val3 OR #attr4 = :val4) AND #attr5 > :val5',
            $params['FilterExpression']
        );
        $this->assertSame(
            ['#attr1' => 'revenda_id', '#attr2' => 'canal_id', '#attr3' => 'usuario_id', '#attr4' => 'vendedor_id', '#attr5' => 'unread'],
            $params['ExpressionAttributeNames']
        );
        $this->assertSame(
            [':val1' => 577, ':val2_0' => 1, ':val2_1' => 2, ':val3' => 10, ':val4' => 10, ':val5' => 0],
            $params['ExpressionAttributeValues']
        );
    }

    public function test_grupo_como_unico_filtro_alem_da_chave_primaria(): void
    {
        $params = $this->params(
            NestedWhereSession::where('sessions.id', 's1')
                ->where(fn ($q) => $q->where('sessions.usuario_id', 10)->orWhereNull('usuario_id'))
        );

        $this->assertSame('#attr1 = :val1', $params['KeyConditionExpression']);
        $this->assertSame(
            '(#attr2 = :val2 OR (attribute_not_exists(#attr3) OR #attr3 = :val3))',
            $params['FilterExpression']
        );
        $this->assertSame('usuario_id', $params['ExpressionAttributeNames']['#attr2']);
    }

    public function test_grupo_dentro_de_grupo(): void
    {
        $params = $this->params(
            NestedWhereSession::where('revenda_id', 577)->where(
                fn ($q) => $q->where('a', 1)->orWhere(fn ($q) => $q->where('b', 2)->where('c', 3))
            )
        );

        $this->assertSame('(#attr2 = :val2 OR (#attr3 = :val3 AND #attr4 = :val4))', $params['FilterExpression']);
    }

    public function test_where_com_array_usa_a_chave_e_os_indices(): void
    {
        $grammar = NestedWhereSession::query()->getQuery()->getGrammar();

        $porId = $grammar->compileSelect(NestedWhereSession::where(['id' => 's1'])->getQuery());
        $this->assertSame('GetItem', $porId['operation']);
        $this->assertSame(['id' => 's1'], $porId['params']['Key']);

        $porIdComFiltro = $grammar->compileSelect(NestedWhereSession::where(['id' => 's1', 'revenda_id' => 577])->getQuery());
        $this->assertSame('Query', $porIdComFiltro['operation']);
        $this->assertSame('#attr1 = :val1', $porIdComFiltro['params']['KeyConditionExpression']);
        $this->assertSame('#attr2 = :val2', $porIdComFiltro['params']['FilterExpression']);

        $porIndice = $grammar->compileSelect(NestedWhereSession::where(['revenda_id' => 577, 'a' => 1])->getQuery());
        $this->assertSame('Query', $porIndice['operation']);
        $this->assertSame('revenda_index', $porIndice['params']['IndexName']);
    }

    public function test_negacao_do_grupo_e_de_clausula_dentro_do_grupo(): void
    {
        $grupo = $this->params(
            NestedWhereSession::where('revenda_id', 577)->whereNot(fn ($q) => $q->where('a', 1)->orWhere('b', 2))
        );
        $this->assertSame('NOT (#attr2 = :val2 OR #attr3 = :val3)', $grupo['FilterExpression']);

        $clausula = $this->params(
            NestedWhereSession::where('revenda_id', 577)->where(
                fn ($q) => $q->where('a', 1)->orWhereNot('b', 2)->orWhereNot(fn ($q) => $q->where('c', 3)->where('d', 4))
            )
        );
        $this->assertSame(
            '(#attr2 = :val2 OR NOT (#attr3 = :val3) OR NOT (#attr4 = :val4 AND #attr5 = :val5))',
            $clausula['FilterExpression']
        );
    }

    public function test_grupo_nao_gera_parenteses_redundantes(): void
    {
        $filtro = fn ($grupo) => $this->params(NestedWhereSession::where('revenda_id', 577)->whereNot($grupo))['FilterExpression'];
        $nulo = '(attribute_not_exists(#attr2) OR #attr2 = :val2)';

        $this->assertSame("NOT {$nulo}", $filtro(fn ($q) => $q->whereNull('a')));
        $this->assertSame("NOT {$nulo}", $filtro(fn ($q) => $q->where(fn ($q) => $q->whereNull('a'))));
        $this->assertSame(
            'NOT ((attribute_not_exists(#attr2) OR #attr2 = :val2) AND (attribute_not_exists(#attr3) OR #attr3 = :val3))',
            $filtro(fn ($q) => $q->whereNull('a')->whereNull('b'))
        );

        $params = $this->params(
            NestedWhereSession::where('revenda_id', 577)->where(
                fn ($q) => $q->where('a', 1)->orWhere(fn ($q) => $q->where(['b' => 2, 'c' => 3]))
            )
        );
        $this->assertSame('(#attr2 = :val2 OR (#attr3 = :val3 AND #attr4 = :val4))', $params['FilterExpression']);
    }

    public function test_where_in_vazio_dentro_do_grupo_nunca_casa(): void
    {
        $params = $this->params(
            NestedWhereSession::where('revenda_id', 577)->where(fn ($q) => $q->where('a', 1)->orWhereIn('b', []))
        );

        $this->assertSame(
            '(#attr2 = :val2 OR (attribute_exists(#attr3) AND attribute_not_exists(#attr3)))',
            $params['FilterExpression']
        );
    }

    public function test_operador_nao_suportado_dentro_do_grupo_falha_em_vez_de_virar_igualdade(): void
    {
        $this->expectException(UnsupportedOperationException::class);

        $this->params(
            NestedWhereSession::where('revenda_id', 577)->where(fn ($q) => $q->where('a', 1)->orWhere('b', '<>', 2))
        );
    }

    public function test_tipo_nao_suportado_dentro_do_grupo_falha_em_vez_de_ser_ignorado(): void
    {
        $this->expectException(UnsupportedOperationException::class);

        $this->params(
            NestedWhereSession::where('revenda_id', 577)
                ->where(fn ($q) => $q->where('a', 1)->orWhereBetween('b', [1, 2]))
        );
    }
}

class NestedWhereSession extends Model
{
    protected $table = 'sessions';

    protected $partitionKey = 'id';

    protected $gsiIndexes = [
        'revenda_index' => ['partition_key' => 'revenda_id', 'sort_key' => 'updated_at'],
    ];
}
