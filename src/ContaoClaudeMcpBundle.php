<?php

declare(strict_types=1);

namespace AndiMb\ContaoClaudeMcpBundle;

use AndiMb\ContaoClaudeMcpBundle\Mcp\Schema;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class ContaoClaudeMcpBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $tables = array_column(Schema::TYPES, 'table');
        $lists = static fn (array $tables, array $never) => static function (array $v) use ($tables, $never): bool {
            foreach ($v as $table => $names) {
                if (!\in_array($table, $tables, true) || array_intersect($names, $never)) {
                    return true;
                }
            }

            return false;
        };

        $definition->rootNode()->children()
            ->scalarNode('base_url')->defaultValue('')->info('Feste Adresse, z. B. https://www.example.org. Leer: die Domain der Anfrage, sofern sie in einem Startpunkt steht.')
                ->validate()->ifTrue(static fn ($v) => '' !== $v && !preg_match('~^(https://|http://localhost(:|/?$)|env_)[^\s?#]*$~', (string) $v))->thenInvalid('base_url muss mit https:// beginnen.')->end()
            ->end()
            ->scalarNode('site_name')->defaultValue('')->info('Name der Website in Claude. Leer: die Domain.')->end()
            ->scalarNode('instructions')->defaultValue('')->info('Eigene Hinweise an Claude, z. B. Schreibweisen oder Zuständigkeiten.')->end()
            ->booleanNode('require_two_factor')->defaultTrue()->info('Nur für lokale Testsysteme abschalten.')->end()
            ->booleanNode('allow_admins')->defaultTrue()->info('Dürfen Administratoren Claude verbinden? Alle anderen brauchen das Recht in Benutzer oder Benutzergruppe.')->end()
            ->booleanNode('test_keys')->defaultFalse()->info('Erlaubt befristete Schlüssel ohne OAuth, zum Ausprobieren mit Claude Code oder dem MCP Inspector.')->end()
            ->booleanNode('claude_button')->defaultTrue()->info('Knopf „Claude“ im Backend und in der Frontend-Vorschau.')->end()
            ->arrayNode('blocked_folders')->info('Ordner unter files/, die Claude nicht sieht, z. B. gekaufte Themes.')->scalarPrototype()
                ->validate()->ifTrue(static fn ($v) => !preg_match('~^files(/(?!\.{1,2}(/|$))[^/\\\\\s]([^/\\\\]*[^/\\\\\s])?)+/?$~Du', (string) $v))->thenInvalid('Ordner bitte genau so angeben, wie sie in der Dateiverwaltung heißen, z. B. files/mein-theme.')->end()->end()
            ->end()
            ->arrayNode('extra_fields')->info('Zusätzlich freigegebene Felder je Tabelle.')->useAttributeAsKey('table')->normalizeKeys(false)
                ->arrayPrototype()->scalarPrototype()->end()->end()
                ->validate()->ifTrue($lists($tables, Schema::NEVER))->thenInvalid('extra_fields enthält eine unbekannte Tabelle oder ein Feld, das nie freigegeben werden darf: %s')->end()
            ->end()
            ->arrayNode('form_tables')->info('Eigene Tabellen, in die Formulare ihre Eingaben speichern dürfen, z. B. tl_anmeldung_*.')->scalarPrototype()
                ->validate()->ifTrue(static fn ($v) => !Schema::isSafeFormPattern((string) $v))->thenInvalid('form_tables erlaubt nur eigene Tabellen, die mit tl_ beginnen, höchstens mit einem * am Ende: %s')->end()->end()
            ->end()
            ->arrayNode('tables')->info('Tabellen anderer Erweiterungen, die Claude bearbeiten darf, z. B. tl_meisterliste_*. Ein einzelnes * gibt alle frei.')->scalarPrototype()
                ->validate()->ifTrue(static fn ($v) => !Schema::isSafeTablePattern((string) $v))->thenInvalid('tables erlaubt nur Tabellen anderer Erweiterungen, die mit tl_ beginnen, höchstens mit einem * am Ende: %s')->end()->end()
            ->end()
            ->arrayNode('extra_types')->info('Zusätzlich freigegebene Seiten- und Modularten (tl_page, tl_module).')->useAttributeAsKey('table')->normalizeKeys(false)
                ->arrayPrototype()->scalarPrototype()->end()->end()
                ->validate()->ifTrue($lists(['tl_page', 'tl_module'], Schema::NEVER_TYPES))->thenInvalid('extra_types enthält eine unbekannte Tabelle oder eine Art, die nie freigegeben werden darf: %s')->end()
            ->end()
        ->end();
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        foreach ($config as $key => $value) {
            $builder->setParameter('contao_claude_mcp.'.$key, 'blocked_folders' === $key ? array_map(static fn ($f) => rtrim($f, '/'), $value) : $value);
        }

        $container->import('../config/services.yaml');
    }
}
