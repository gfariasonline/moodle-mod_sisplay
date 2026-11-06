<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Brazilian Portuguese strings for the SIS Play module.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['blockeddomains'] = 'Domínios bloqueados';
$string['blockeddomains_desc'] = 'Vídeos hospedados nesses domínios, e em seus subdomínios, não podem ser adicionados a uma atividade. Informe um domínio por linha.';
$string['blockseek'] = 'Impedir avançar no vídeo';
$string['blockseek_help'] = 'Quando ativada, o player não permite que o aluno avance além do ponto já assistido. Isso só é aplicado no player: a porcentagem assistida é sempre calculada pelo servidor.';
$string['completiondetail:percent'] = 'Assistir a {$a}% do vídeo';
$string['completionpercent'] = 'Porcentagem assistida exigida';
$string['completionpercent_help'] = 'A porcentagem do vídeo que o aluno deve ter assistido para concluir a atividade. Informe 0 para não definir nenhuma exigência.';
$string['completionpercentenabled'] = 'Exigir porcentagem assistida';
$string['completionpercentrange'] = 'A porcentagem deve estar entre 1 e 100.';
$string['durationpreview'] = 'Duração do vídeo';
$string['durationpreview_detected'] = 'Detectada: {$a}. Ela será salva com a atividade.';
$string['durationpreview_failed'] = 'Não foi possível detectar a duração aqui. Ela será definida quando você abrir a atividade pela primeira vez.';
$string['durationpreview_measuring'] = 'Detectando a duração…';
$string['durationpreview_na'] = 'A duração será definida quando você abrir a atividade pela primeira vez.';
$string['embedhostnotallowed'] = 'Um embed genérico não pode apontar para este site, para localhost ou para um endereço IP.';
$string['invalidsource'] = 'Este não é um endereço ou id válido para a origem de vídeo selecionada. Links diretos e incorporações devem usar https.';
$string['maxspeedfactor'] = 'Fator máximo de velocidade de reprodução';
$string['maxspeedfactor_desc'] = 'O servidor aceita, no máximo, esta quantidade de segundos de vídeo assistido para cada segundo decorrido desde o relatório anterior (mais uma pequena margem). Valores mais altos toleram reprodução mais rápida e redes lentas, mas facilitam a falsificação do progresso.';
$string['migratealready'] = 'Já migrada';
$string['migratebeing'] = 'Em migração';
$string['migratecolactivity'] = 'Atividade';
$string['migratecolselect'] = 'Selecionar';
$string['migratecolsource'] = 'Origem';
$string['migratecolstate'] = 'Situação';
$string['migratecolwhat'] = 'O que acontece';
$string['migrateconfirm'] = 'Confirmar a migração';
$string['migrateconfirmbutton'] = 'Migrar';
$string['migrateconfirmtext'] = 'Uma atividade SIS Play será criada para cada atividade abaixo, com o progresso, as notas e a conclusão dos alunos. A atividade original é ocultada, não excluída, e você poderá desfazer a migração depois. O trabalho é executado em segundo plano.';
$string['migratedwarning_autoplaydiscarded'] = 'A reprodução automática não é suportada pelo SIS Play e foi descartada.';
$string['migratedwarning_markersdiscarded'] = 'Os marcadores não são suportados pelo SIS Play e foram descartados.';
$string['migrateentryerror'] = '{$a->reason}: {$a->message}';
$string['migrateentryorphan'] = 'Módulo do curso {$a->cmid}: {$a->reason}';
$string['migrateentryuser'] = 'Usuário {$a->userid}: {$a->detail}';
$string['migrateerrors'] = 'Erros';
$string['migratefailedlabel'] = 'Falha na migração';
$string['migratefromsupervideo'] = 'Migrar do SuperVideo';
$string['migrateintro'] = 'Selecione as atividades SuperVideo deste curso a serem migradas para o SIS Play. As atividades que não podem ser migradas são listadas com o motivo e permanecem como estão.';
$string['migratenoactivities'] = 'Este curso não tem atividades SuperVideo.';
$string['migratenotconfirmed'] = 'A migração não foi confirmada e nada foi alterado.';
$string['migratenothingselected'] = 'Selecione pelo menos uma atividade que possa ser migrada.';
$string['migrateopennew'] = 'Abrir a atividade SIS Play';
$string['migrateorphan_deletefailed'] = 'o novo módulo ainda não pôde ser removido; desfaça novamente para tentar de novo';
$string['migrateorphan_manualcleanup'] = 'o novo módulo deve ser removido manualmente';
$string['migrateorphans'] = 'Módulos deixados por um desfazer';
$string['migratequeued'] = 'A migração foi colocada na fila e é executada em segundo plano. Recarregue esta página para acompanhar a situação.';
$string['migratereason_blockeddomain'] = 'O domínio do vídeo está bloqueado neste site.';
$string['migratereason_driveunsupported'] = 'Vídeos do Google Drive não são suportados pelo SIS Play.';
$string['migratereason_insecureurl'] = 'Endereço inseguro: somente https é aceito.';
$string['migratereason_invalidsource'] = 'O endereço ou id do vídeo não é válido.';
$string['migratereason_missingfile'] = 'O arquivo de vídeo enviado não foi encontrado no armazenamento de arquivos.';
$string['migratereason_ottflixunsupported'] = 'Vídeos do OTTFlix não são suportados pelo SIS Play.';
$string['migratereason_pandaunsupported'] = 'Vídeos do Panda não são suportados pelo SIS Play.';
$string['migratereason_unknownorigin'] = 'A origem do vídeo não é reconhecida.';
$string['migratereportfor'] = 'Relatório de {$a}';
$string['migrateselected'] = 'Migrar atividades selecionadas';
$string['migratetablecaption'] = 'Atividades SuperVideo do curso';
$string['migratetask'] = 'Migrar as atividades de vídeo originais de um curso';
$string['migrateunavailable'] = 'O plugin SuperVideo não está instalado em uma versão que esta migração reconheça, portanto não há nada para migrar.';
$string['migrateundo'] = 'Desfazer';
$string['migrateundoconfirm'] = 'A atividade original será exibida novamente, as referências voltarão a apontar para ela e a atividade SIS Play será removida. Desfazer esta migração?';
$string['migrateundofailed'] = 'Não foi possível desfazer a migração. Nada foi alterado; consulte o relatório para mais detalhes.';
$string['migrateundolocked'] = 'A migração está em execução ou sendo desfeita. Tente novamente em instantes.';
$string['migrateundoloss'] = '{$a} aluno(s) têm progresso de visualização que existe apenas na atividade SIS Play. Ele será perdido se você desfizer a migração. Desfazer mesmo assim?';
$string['migrateundone'] = 'A migração foi desfeita.';
$string['migrateundonothing'] = 'Não há nada para desfazer nesta atividade.';
$string['migrateundopartial'] = 'A migração foi desfeita, mas o módulo SIS Play ainda não pôde ser removido. Desfaça novamente para tentar de novo; consulte o relatório.';
$string['migrateunknownresult'] = 'A ação terminou com um resultado inesperado. Nada mais foi feito; verifique o relatório.';
$string['migratewarning_autoplaydiscarded'] = 'A reprodução automática não é suportada pelo SIS Play e será descartada.';
$string['migratewarning_gradeitem_still_counts'] = 'O item de nota da atividade original ainda conta no total do curso.';
$string['migratewarning_markersdiscarded'] = 'Os marcadores não são suportados pelo SIS Play e serão descartados.';
$string['migratewarning_repeated_call'] = 'As referências já foram redirecionadas; as adicionadas à atividade original depois disso não foram.';
$string['migratewarning_single_gradeitem'] = 'Apenas uma das duas atividades tem item de nota, portanto as notas não foram movidas.';
$string['migratewillmigrate'] = 'Será migrada';
$string['migratewillnot'] = 'Não será migrada';
$string['migrationstate_done'] = 'Migrada';
$string['migrationstate_failed'] = 'Falhou';
$string['migrationstate_planned'] = 'Planejada';
$string['migrationstate_running'] = 'Em execução';
$string['migrationstate_skipped'] = 'Não migrada';
$string['migrationstate_undone'] = 'Desfeita';
$string['mobileembednote'] = 'Este vídeo é exibido apenas para visualização; seu progresso não pode ser acompanhado.';
$string['mobileerror_media'] = 'Erro no elemento de mídia';
$string['mobileerror_start'] = 'Não foi possível iniciar o player';
$string['mobileerror_unknown'] = 'desconhecido';
$string['mobileerror_vimeo'] = 'Erro no player do Vimeo';
$string['mobileerror_youtube'] = 'Erro no player do YouTube';
$string['mobileplayererror'] = 'Não foi possível iniciar o vídeo. Puxe para baixo para atualizar a página e tente novamente.';
$string['modulename'] = 'SIS Play';
$string['modulename_help'] = 'A atividade SIS Play reproduz um vídeo do YouTube, do Vimeo, de um arquivo enviado ou de um link direto, e registra quanto dele cada aluno realmente assistiu. A atividade pode ser concluída e receber nota com base na porcentagem assistida.';
$string['modulenameplural'] = 'SIS Play';
$string['nosisplays'] = 'Não há atividades SIS Play neste curso.';
$string['novideo'] = 'Ainda não há vídeo para reproduzir.';
$string['origin_migrated'] = 'Migrado';
$string['origin_tracked'] = 'Acompanhado';
$string['playersize'] = 'Tamanho do player';
$string['pluginadministration'] = 'Administração do SIS Play';
$string['pluginname'] = 'SIS Play';
$string['privacy:metadata:external:ip'] = 'O endereço IP do aluno, enviado pelo navegador quando o vídeo é reproduzido.';
$string['privacy:metadata:external:referrer'] = 'O endereço da página onde o vídeo está incorporado, enviado pelo navegador quando o vídeo é reproduzido.';
$string['privacy:metadata:external:thirdparty'] = 'Quando um vídeo é reproduzido a partir de um link direto, de uma transmissão m3u8 ou de um embed genérico, o navegador do aluno contata o servidor desse vídeo, que recebe o endereço IP do aluno e o endereço da página (referrer).';
$string['privacy:metadata:external:videoid'] = 'O identificador do vídeo que é reproduzido.';
$string['privacy:metadata:external:vimeo'] = 'Quando um vídeo do Vimeo é reproduzido, o navegador contata o Vimeo, que recebe o endereço IP do aluno, o endereço da página e o identificador do vídeo.';
$string['privacy:metadata:external:youtube'] = 'Quando um vídeo do YouTube é reproduzido, o navegador contata o YouTube, que fornece o script da API de iframe e recebe o endereço IP do aluno, o endereço da página e o identificador do vídeo.';
$string['privacy:metadata:sisplay_migration'] = 'O plugin mantém um registro das migrações de curso, incluindo quem executou cada uma.';
$string['privacy:metadata:sisplay_migration:courseid'] = 'O curso que foi migrado.';
$string['privacy:metadata:sisplay_migration:newcmid'] = 'O módulo de curso criado pela migração.';
$string['privacy:metadata:sisplay_migration:newinstance'] = 'A atividade criada pela migração.';
$string['privacy:metadata:sisplay_migration:oldcmid'] = 'O módulo do curso original que foi migrado.';
$string['privacy:metadata:sisplay_migration:oldinstance'] = 'A atividade original que foi migrada.';
$string['privacy:metadata:sisplay_migration:reason'] = 'O motivo pelo qual a migração foi ignorada ou falhou, se foi o caso.';
$string['privacy:metadata:sisplay_migration:report'] = 'O relatório da migração, que lista os ids dos alunos que precisam de revisão ou que falharam.';
$string['privacy:metadata:sisplay_migration:snapshot'] = 'O estado da atividade original antes da migração, usado para desfazê-la.';
$string['privacy:metadata:sisplay_migration:state'] = 'A situação da migração.';
$string['privacy:metadata:sisplay_migration:timecreated'] = 'Quando a migração foi planejada.';
$string['privacy:metadata:sisplay_migration:timemodified'] = 'Quando a migração foi atualizada pela última vez.';
$string['privacy:metadata:sisplay_migration:userid'] = 'O usuário que executou a migração.';
$string['privacy:metadata:sisplay_progress'] = 'O plugin armazena quanto de cada vídeo um aluno assistiu.';
$string['privacy:metadata:sisplay_progress:batchids'] = 'Os identificadores dos lotes de progresso mais recentes, usados para ignorar relatos repetidos.';
$string['privacy:metadata:sisplay_progress:intervals'] = 'Os intervalos assistidos combinados, em milissegundos.';
$string['privacy:metadata:sisplay_progress:lastbeat'] = 'A leitura do relógio do último lote aceito.';
$string['privacy:metadata:sisplay_progress:lastpositionms'] = 'A última posição de reprodução, usada para retomar.';
$string['privacy:metadata:sisplay_progress:legacycompleted'] = 'Se o aluno tinha concluído a atividade original antes de uma migração.';
$string['privacy:metadata:sisplay_progress:legacygrade'] = 'A nota herdada da atividade original, se houver.';
$string['privacy:metadata:sisplay_progress:origin'] = 'Se o progresso foi acompanhado aqui ou migrado.';
$string['privacy:metadata:sisplay_progress:percent'] = 'A porcentagem assistida.';
$string['privacy:metadata:sisplay_progress:timecreated'] = 'Quando o registro de progresso foi criado.';
$string['privacy:metadata:sisplay_progress:timemodified'] = 'Quando o registro de progresso foi atualizado pela última vez.';
$string['privacy:metadata:sisplay_progress:userid'] = 'O aluno ao qual o progresso pertence.';
$string['privacy:metadata:sisplay_progress:watchedms'] = 'O total de milissegundos assistidos.';
$string['progresslocktimeout'] = 'Seu progresso não pôde ser salvo neste momento porque a atividade está ocupada. Tente novamente em instantes.';
$string['report'] = 'Relatórios';
$string['reportaverage'] = 'Média assistida';
$string['reportbacktolist'] = 'Voltar para a lista';
$string['reportcardsnote'] = 'Os cartões de resumo e a curva de retenção seguem apenas o filtro de grupo; a tabela segue também o filtro de situação.';
$string['reportcompleted'] = 'Concluíram';
$string['reportdetail'] = 'Detalhe';
$string['reportdownloadcsv'] = 'Baixar o relatório em CSV';
$string['reportfailedusers'] = 'Alunos que não puderam ser migrados';
$string['reportlastbeat'] = 'Último relatório';
$string['reportlinks'] = 'Links para a atividade original';
$string['reportmapend'] = 'Fim (ms)';
$string['reportmaplabel'] = 'Intervalos assistidos (o mapa é desenhado quando há suporte a scripts).';
$string['reportmapstart'] = 'Início (ms)';
$string['reportmigrated'] = 'Alunos migrados';
$string['reportnointervals'] = 'Nenhum progresso registrado ainda.';
$string['reportnotmigratable'] = 'Atividades que não podem ser migradas';
$string['reportofenrolled'] = 'de {$a} inscritos';
$string['reportopened'] = 'Abriram o vídeo';
$string['reportorigin'] = 'Origem';
$string['reportpercent'] = '% assistido';
$string['reportposition'] = 'Última posição';
$string['reportretention'] = 'Retenção: quantos alunos assistiram a cada parte do vídeo';
$string['reportretentionaria'] = 'Curva de retenção: {$a->first}% dos alunos assistiram ao início do vídeo e {$a->last}% ao final; o ponto mais baixo é {$a->min}%.';
$string['reportretentioncaption'] = 'Porcentagem dos {$a} alunos que assistiram a cada parte do vídeo, do início (esquerda) ao fim (direita)';
$string['reportretentionnoduration'] = 'A curva de retenção precisa da duração do vídeo, que ainda não é conhecida.';
$string['reportretentionnolearners'] = 'Não há alunos para os quais desenhar a curva de retenção.';
$string['reportretentionrange'] = '(duração do vídeo: {$a})';
$string['reportretentionseries'] = 'Alunos que assistiram a esta parte (%)';
$string['reportretentionyaxis'] = '% dos alunos';
$string['reportreview'] = 'Alunos para revisar';
$string['reportroleoverrides'] = 'Substituições de permissão de papel na atividade original';
$string['reportstatus'] = 'Situação';
$string['reportstatusall'] = 'Todos';
$string['reportstatuscompleted'] = 'Concluído';
$string['reportstatusinprogress'] = 'Em andamento';
$string['reportstatuslabel'] = '{$a->label}: {$a->count} ({$a->percent}%)';
$string['reportstatusnotstarted'] = 'Não iniciado';
$string['reporttitle'] = 'Relatório de visualização';
$string['reporttotaltime'] = 'Tempo total assistido';
$string['reportuser'] = 'Aluno';
$string['reportviewdetail'] = 'Ver';
$string['reportwarnings'] = 'Avisos';
$string['reportwatched'] = 'Tempo assistido';
$string['resetprogress'] = 'Excluir o progresso de visualização';
$string['scalesnotsupported'] = 'Escalas não são suportadas. Use um valor em pontos.';
$string['showcontrols'] = 'Exibir os controles do player';
$string['showcontrols_help'] = 'Quando desativada, o elemento de vídeo oculta seus controles e um clique reproduz ou pausa o vídeo. Para YouTube e Vimeo, o player é solicitado a ocultar seus controles; o Vimeo só respeita isso em algumas contas.';
$string['sisplay:addinstance'] = 'Adicionar uma nova atividade SIS Play';
$string['sisplay:migrate'] = 'Migrar atividades SuperVideo para o SIS Play';
$string['sisplay:view'] = 'Ver atividades SIS Play';
$string['sisplay:viewreports'] = 'Ver os relatórios de visualização das atividades SIS Play';
$string['sourceblocked'] = 'Vídeos deste domínio não são permitidos neste site.';
$string['sourceblockedplayer'] = 'O domínio deste vídeo foi bloqueado pelo administrador do site, por isso ele não pode ser reproduzido.';
$string['sourcefile'] = 'Arquivo de vídeo';
$string['sourcefile_required'] = 'Envie um arquivo de vídeo.';
$string['sourceref'] = 'URL ou id do vídeo';
$string['sourceref_help'] = 'O endereço do vídeo ou, para YouTube e Vimeo, o id dele. Links diretos e incorporações devem usar https.';
$string['sourceref_required'] = 'Informe a URL ou o id do vídeo.';
$string['sourcetype'] = 'Origem do vídeo';
$string['sourcetype_embed'] = 'Incorporação genérica (somente visualização, sem acompanhamento)';
$string['sourcetype_link'] = 'Link direto (mp4 ou m3u8)';
$string['sourcetype_upload'] = 'Arquivo enviado';
$string['sourcetype_vimeo'] = 'Vimeo';
$string['sourcetype_youtube'] = 'YouTube';
$string['toomanysegments'] = 'Há segmentos de vídeo demais em uma única requisição. O limite é {$a}.';
$string['videosection'] = 'Vídeo';
$string['watchedmap'] = 'Partes assistidas do vídeo';
