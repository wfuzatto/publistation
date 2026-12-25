# Referência municipal

`municipalities.csv` reúne códigos, nomes e UFs da [API de localidades do IBGE](https://servicodados.ibge.gov.br/api/v1/localidades/municipios), população do [Censo 2022, tabela 4709, variável 93](https://servicodados.ibge.gov.br/api/v3/agregados/4709/periodos/2022/variaveis/93?localidades=N6%5Ball%5D) e coordenadas de referência de [Municípios Brasileiros](https://github.com/kelvins/Municipios-Brasileiros/tree/503e2f70bbf1b4b7ec0b1f68b09086ccc38fe861). A licença MIT da fonte de coordenadas acompanha o arquivo em `LICENSE-municipalities.txt`.

Municípios criados após o Censo 2022 podem não ter população registrada. As coordenadas são pontos de referência e as distâncias calculadas são em linha reta.

Na configuração do hotel, o PubliStation associa cada município cadastrado à população residente do Censo 2022 por nome e UF normalizados. Os totais contam cada município uma vez e indicam a cobertura dos dados. Municípios sem correspondência ficam fora da soma. A população residente serve como referência de escala e não representa a quantidade de contatos disponíveis ou de potenciais hóspedes qualificados.

Para atualizar os dados, execute `python bin/update_municipalities.py` na raiz do projeto. O script valida os códigos, as coordenadas e a quantidade de municípios antes de gravar os arquivos.
