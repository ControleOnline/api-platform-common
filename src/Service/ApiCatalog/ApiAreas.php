<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/**
 * Business areas of the catalog and the everyday Portuguese words for its resources, so "pedidos" finds Order.
 * The area is the module that owns the class; a declared endpoint may name another one.
 */
final class ApiAreas
{
    private const OTHER = 'system';

    /** Module or declared area => what a person would look for there. */
    public const LABELS = [
        'orders' => 'Pedidos, vendas e filas de produção',
        'people' => 'Clientes, empresas, fornecedores e funcionários',
        'financial' => 'Financeiro: faturas, pagamentos e carteiras',
        'products' => 'Produtos, categorias e estoque',
        'marketplaces' => 'Marketplaces: Mercado Livre, Shopee, Amazon',
        'logistic' => 'Entregas, rotas e transporte',
        'tasks' => 'Tarefas e chamados',
        'contract' => 'Contratos e documentos assinados',
        'accounting' => 'Notas fiscais e contabilidade',
        'integration' => 'Integrações',
        'users' => 'Usuários e acesso',
        'report' => 'Relatórios',
        'health' => 'Saúde da própria pessoa: peso, composição corporal, passos, sono e aparelhos',
        self::OTHER => 'Configurações, arquivos e dados de apoio',
    ];

    /** Word in the resource name => how people call it. */
    private const WORDS = [
        'Address' => 'endereço', 'Absence' => 'falta ausência', 'Attendance' => 'ponto presença', 'Adjustment' => 'ajuste',
        'Category' => 'categoria', 'City' => 'cidade', 'Company' => 'empresa', 'Config' => 'configuração',
        'Contract' => 'contrato', 'Country' => 'país', 'Courier' => 'entregador motoboy', 'Cron' => 'agendamento rotina',
        'Delivery' => 'entrega frete', 'Device' => 'dispositivo equipamento', 'Display' => 'tela painel',
        'District' => 'bairro', 'Document' => 'documento cpf cnpj', 'Email' => 'e-mail', 'Employee' => 'funcionário',
        'File' => 'arquivo anexo', 'Health' => 'saúde', 'Hour' => 'hora horário', 'Import' => 'importação', 'Insights' => 'indicadores resumo',
        'Inventory' => 'estoque saldo depósito', 'Invoice' => 'fatura conta cobrança boleto', 'Language' => 'idioma',
        'Link' => 'vínculo', 'Log' => 'histórico auditoria', 'Logistic' => 'logística entrega', 'Mdfe' => 'manifesto fiscal',
        'Metric' => 'medida', 'Notification' => 'notificação aviso', 'Order' => 'pedido venda', 'Package' => 'pacote plano',
        'Payment' => 'pagamento', 'People' => 'cliente pessoa empresa fornecedor', 'Phone' => 'telefone celular',
        'Product' => 'produto item', 'Queue' => 'fila produção', 'Routes' => 'rota', 'Schedule' => 'escala agenda horário',
        'Showcase' => 'vitrine', 'Shipments' => 'envio etiqueta', 'Spool' => 'impressão', 'State' => 'estado uf',
        'Status' => 'situação', 'Street' => 'rua', 'Task' => 'tarefa chamado atendimento', 'Tax' => 'imposto nota fiscal',
        'Translate' => 'tradução', 'User' => 'usuário login', 'Vehicle' => 'veículo', 'Vehicles' => 'veículo',
        'Wallet' => 'carteira conta bancária saldo', 'Companies' => 'empresa minhas empresas', 'Interation' => 'comentário interação',
    ];

    public static function ofClass(string $class): string
    {
        return self::ofFile(class_exists($class) || interface_exists($class) ? (string) (new \ReflectionClass($class))->getFileName() : '');
    }

    public static function ofFile(string $file): string
    {
        // "vendor" matters: the application itself may live in a folder called controleonline.
        return self::known(preg_match('#[\\\\/]vendor[\\\\/]controleonline[\\\\/]([^\\\\/]+)[\\\\/]#', $file, $matches) === 1 ? $matches[1] : '');
    }

    public static function known(string $area): string
    {
        return isset(self::LABELS[$area]) ? $area : self::OTHER;
    }

    /** Portuguese words for a resource name such as OrderInvoice. */
    public static function keywords(string $resource): string
    {
        $words = array_intersect_key(self::WORDS, array_flip(preg_split('/(?<!^)(?=[A-Z])/', $resource) ?: []));

        return implode(' ', $words);
    }
}
