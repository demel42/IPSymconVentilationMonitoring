<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/common.php';
require_once __DIR__ . '/../libs/local.php';

class VentilationMonitoring extends IPSModuleStrict
{
    use VentilationMonitoring\StubsCommonLib;
    use VentilationMonitoringLocalLib;

    public static $LOWERING_MODE_TEMP = 0;
    public static $LOWERING_MODE_TRIGGER = 1;
    public static $LOWERING_MODE_SCRIPT = 2;

    public static $TEMP_CHANGE_KEEP = 0;
    public static $TEMP_CHANGE_STOP = 1;
    public static $TEMP_CHANGE_IGNORE = 2;

    private static $semaphoreTM = 5 * 1000;

    private $SemaphoreID;

    public function __construct(int $InstanceID)
    {
        parent::__construct($InstanceID);

        $this->CommonConstruct(__DIR__);
        $this->SemaphoreID = __CLASS__ . '_' . $InstanceID;
    }

    public function __destruct()
    {
        $this->CommonDestruct();
    }

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyBoolean('module_disable', false);

        $this->RegisterPropertyString('open_conditions', json_encode([]));
        $this->RegisterPropertyString('tilt_conditions', json_encode([]));

        $this->RegisterPropertyBoolean('monitoring_control', false);

        $this->RegisterPropertyInteger('delay_value', 30);
        $this->RegisterPropertyInteger('delay_varID', 0);
        $this->RegisterPropertyInteger('delay_timeunit', self::$TIMEUNIT_SECONDS);

        $this->RegisterPropertyFloat('heating_limit', 18);

        $this->RegisterPropertyInteger('lowering_mode', self::$LOWERING_MODE_TEMP);
        $this->RegisterPropertyFloat('lowering_temp_value', 12);
        $this->RegisterPropertyInteger('lowering_temp_varID', 0);
        $this->RegisterPropertyInteger('lowering_trigger', 1);
        $this->RegisterPropertyInteger('lowering_scriptID', 0);
        $this->RegisterPropertyString('lowering_targets', json_encode([]));
        $this->RegisterPropertyInteger('lowering_temp_change', self::$TEMP_CHANGE_KEEP);

        $this->RegisterPropertyString('durations', json_encode([]));

        $this->RegisterPropertyString('notice_script', '');

        $this->RegisterPropertyInteger('pause_value', 0);
        $this->RegisterPropertyInteger('pause_varID', 0);
        $this->RegisterPropertyInteger('pause_timeunit', self::$TIMEUNIT_MINUTES);

        $this->RegisterPropertyInteger('max_repetitions', 0);

        $this->RegisterPropertyBoolean('notification_control', false);

        $this->RegisterPropertyBoolean('with_calculations', false);
        $this->RegisterPropertyBoolean('with_reduce_humidity', false);
        $this->RegisterPropertyBoolean('with_risk_of_mold', false);

        $this->RegisterPropertyInteger('outside_temp_varID', 0);
        $this->RegisterPropertyInteger('outside_hum_varID', 0);
        $this->RegisterPropertyInteger('indoor_temp_varID', 0);
        $this->RegisterPropertyInteger('indoor_hum_varID', 0);
        $this->RegisterPropertyInteger('air_pressure_varID', 0);

        $this->RegisterPropertyFloat('thermal_resistance', 0);

        $this->RegisterPropertyFloat('mold_hum_min', 60);

        $this->RegisterPresentationProperty();

        $this->RegisterAttributeString('state', json_encode([]));

        $this->RegisterAttributeString('UpdateInfo', json_encode([]));
        $this->RegisterAttributeString('ModuleStats', json_encode([]));

        $this->RegisterTimer('CheckTimer', 0, 'IPS_RequestAction(' . $this->InstanceID . ', "CheckTimer", "");');

        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
    }

    public function Migrate(string $JSONData): string
    {
        parent::Migrate($JSONData);

        $data = $this->MigrateDecode($JSONData);
        if ($data == false) {
            return '';
        }
        $changed = $this->MigratePresentationProperty($data);
        return $changed ? $this->MigrateEncode($data) : '';
    }

    public function MessageSink(int $timestamp, int $senderID, int $message, array $data): void
    {
        parent::MessageSink($timestamp, $senderID, $message, $data);

        if ($message == IPS_KERNELMESSAGE && $data[0] == KR_READY) {
            $module_disable = $this->ReadPropertyBoolean('module_disable');
            if ($module_disable == false) {
                IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ',"RestoreState", "");');
            } else {
                IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ',"StopVentilation", "");');
            }
        }

        if (IPS_GetKernelRunlevel() == KR_READY && $message == VM_UPDATE && $data[1] == true /* changed */) {
            $this->SendDebug(__FUNCTION__, 'timestamp=' . $timestamp . ', senderID=' . $senderID . ', message=' . $message . ', data=' . print_r($data, true), 0);
            IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ',"CheckConditions", "");');
        }
    }

    private function GetJsonProperty(string $name)
    {
        $j = @json_decode($this->ReadPropertyString($name), true);
        return is_array($j) ? $j : [];
    }

    private function GetState()
    {
        $jstate = @json_decode($this->ReadAttributeString('state'), true);
        return is_array($jstate) ? $jstate : [];
    }

    // Timer setzen und den Fälligkeitszeitpunkt im Zustand vermerken (für die Wiederherstellung nach einem Neustart);
    // der Zustand muss danach noch gespeichert werden
    private function SetCheckTimer(int $sec, array &$jstate)
    {
        if ($sec > 0) {
            $jstate['due'] = time() + $sec;
        } else {
            unset($jstate['due']);
        }
        $this->MaintainTimer('CheckTimer', $sec * 1000);
    }

    private function IsVentilationPhase(array $jstate)
    {
        return in_array($jstate['step'] ?? 'inactive', ['delay', 'lowered', 'notified']);
    }

    // nach Neustart bzw. ApplyChanges(): Timer und Überwachung der Soll-Temperaturen einer laufenden Lüftungsphase wiederherstellen
    private function RestoreState()
    {
        if ($this->CheckStatus() == self::$STATUS_INVALID) {
            $this->SendDebug(__FUNCTION__, $this->GetStatusText() . ' => skip', 0);
            return;
        }

        if (IPS_SemaphoreEnter($this->SemaphoreID, self::$semaphoreTM) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to lock sempahore ' . $this->SemaphoreID, 0);
            return;
        }

        $jstate = $this->GetState();
        $this->SendDebug(__FUNCTION__, 'state=' . print_r($jstate, true), 0);

        $closureState = $this->GetValue('ClosureState');
        if ($closureState != self::$CLOSURE_STATE_CLOSE && $this->IsVentilationPhase($jstate)) {
            $step = $jstate['step'];
            if ($step != 'delay') {
                $this->MonitorTemperature(true);
            }
            $due = (int) ($jstate['due'] ?? 0);
            if ($due > 0) {
                $sec = max($due - time(), 1);
                $this->MaintainTimer('CheckTimer', $sec * 1000);
                $msg = 'restored ventilation phase (step=' . $step . '), timer in ' . $sec . 's';
            } else {
                $msg = 'restored ventilation phase (step=' . $step . '), no timer';
            }
            $this->SendDebug(__FUNCTION__, $msg, 0);
            $this->AddModuleActivity($msg);
        }

        IPS_SemaphoreLeave($this->SemaphoreID);
    }

    // laufende Lüftungsphase beenden (Instanz deaktiviert bzw. Konfiguration ungültig): Timer stoppen, Temperaturen zurücksetzen
    private function StopVentilation(string $reason)
    {
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }

        if (IPS_SemaphoreEnter($this->SemaphoreID, self::$semaphoreTM) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to lock sempahore ' . $this->SemaphoreID, 0);
            return;
        }

        $jstate = $this->GetState();
        if ($this->IsVentilationPhase($jstate) || $this->GetTimerInterval('CheckTimer') > 0) {
            $this->MonitorTemperature(false);
            $this->AdjustTemperature(false, $jstate);
            $jstate['duration'] = 0;
            $this->SetCheckTimer(0, $jstate);
            $this->SendDebug(__FUNCTION__, 'new state=' . print_r($jstate, true), 0);
            $this->WriteAttributeString('state', json_encode($jstate));
            if (@$this->GetIDForIdent('TriggerTime') != false) {
                $this->SetValue('TriggerTime', 0);
            }
            $msg = $reason . ' => stopped ventilation phase';
            $this->SendDebug(__FUNCTION__, $msg, 0);
            $this->AddModuleActivity($msg);
        }

        IPS_SemaphoreLeave($this->SemaphoreID);
    }

    private function CheckModuleConfiguration()
    {
        $r = [];

        if ($this->GetJsonProperty('open_conditions') == [] && $this->GetJsonProperty('tilt_conditions') == []) {
            $this->SendDebug(__FUNCTION__, '"open_conditions" and "tilt_conditions" must be defined', 0);
            $r[] = $this->Translate('Minimum one condition (open/tiled) must be defined');
        }

        $with_reduce_humidity = $this->ReadPropertyBoolean('with_reduce_humidity');
        if ($with_reduce_humidity) {
            $propertyNames = [
                'outside_temp_varID' => 'Outside temperature',
                'outside_hum_varID'  => 'Outside humidity',
                'indoor_temp_varID'  => 'Indoor temperature',
                'indoor_hum_varID'   => 'Indoor humidity',
                'air_pressure_varID' => 'Air pressure',
            ];
            foreach ($propertyNames as $propertyName => $desc) {
                $varID = $this->ReadPropertyInteger($propertyName);
                if ($this->IsValidID($varID) == false || IPS_VariableExists($varID) == false) {
                    $this->SendDebug(__FUNCTION__, '"' . $propertyName . '" is undefined or invalid', 0);
                    $field = $this->Translate($desc);
                    $r[] = $this->TranslateFormat('To calculate "Reduce humidity possible", Field "{$field}" must be configured', ['{$field}' => $field]);
                }
            }
        }

        $with_risk_of_mold = $this->ReadPropertyBoolean('with_risk_of_mold');
        if ($with_risk_of_mold) {
            $propertyNames = [
                'outside_temp_varID' => 'Outside temperature',
                'indoor_temp_varID'  => 'Indoor temperature',
                'indoor_hum_varID'   => 'Indoor humidity',
            ];
            foreach ($propertyNames as $propertyName => $desc) {
                $varID = $this->ReadPropertyInteger($propertyName);
                if ($this->IsValidID($varID) == false || IPS_VariableExists($varID) == false) {
                    $this->SendDebug(__FUNCTION__, '"' . $propertyName . '" is undefined or invalid', 0);
                    $field = $this->Translate($desc);
                    $r[] = $this->TranslateFormat('To calculate "Risk of mold", Field "{$field}" must be configured', ['{$field}' => $field]);
                }
            }
            $thermal_resistance = $this->ReadPropertyFloat('thermal_resistance');
            if ($thermal_resistance == 0) {
                $this->SendDebug(__FUNCTION__, '"thermal_resistance" is undefined or invalid', 0);
                $field = $this->Translate('Total thermal resistance of outer wall');
                $r[] = $this->TranslateFormat('To calculate "Risk of mold", Field "{$field}" must be configured', ['{$field}' => $field]);
            }
        }

        $max_repetitions = $this->ReadPropertyInteger('max_repetitions');
        if ($max_repetitions != 0) {
            $pause_value = $this->ReadPropertyInteger('pause_value');
            $pause_varID = $this->ReadPropertyInteger('pause_varID');
            if ($pause_value == 0 && IPS_VariableExists($pause_varID) == false) {
                $r[] = $this->Translate('Number of repetitions is configured, but neither a fixed value nor the variable');
            }
        }

        return $r;
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        // Variablenprofile nur ohne Darstellungen anlegen; vorhandene bleiben erhalten
        if ($this->UsePresentation() == false) {
            $this->InstallVarProfiles(false);
        }

        $propertyNames = [
            'delay_varID',
            'pause_varID',
            'lowering_temp_varID',
            'lowering_scriptID',
            'outside_temp_varID',
            'outside_hum_varID',
            'indoor_temp_varID',
            'indoor_hum_varID',
            'air_pressure_varID',
        ];
        $this->MaintainReferences($propertyNames);

        $propertyNames = ['notice_script'];
        foreach ($propertyNames as $name) {
            $text = $this->ReadPropertyString($name);
            $this->MaintainReferences4Script($text);
        }

        $varIDs = [];
        $open_conditions = $this->GetJsonProperty('open_conditions');
        if ($open_conditions != []) {
            foreach ($open_conditions as $condition) {
                $vars = $condition['rules']['variable'];
                foreach ($vars as $var) {
                    $variableID = $var['variableID'];
                    if (in_array($variableID, $varIDs) == false) {
                        $varIDs[] = $variableID;
                    }
                    if ($this->GetArrayElem($var, 'type', 0) == 1 /* compare with variable */) {
                        $oid = $var['value'];
                        if (in_array($oid, $varIDs) == false) {
                            $varIDs[] = $oid;
                        }
                    }
                }
            }
        }
        $tilt_conditions = $this->GetJsonProperty('tilt_conditions');
        if ($tilt_conditions != []) {
            foreach ($tilt_conditions as $condition) {
                $vars = $condition['rules']['variable'];
                foreach ($vars as $var) {
                    $variableID = $var['variableID'];
                    if (in_array($variableID, $varIDs) == false) {
                        $varIDs[] = $variableID;
                    }
                    if ($this->GetArrayElem($var, 'type', 0) == 1 /* compare with variable */) {
                        $oid = $var['value'];
                        if (in_array($oid, $varIDs) == false) {
                            $varIDs[] = $oid;
                        }
                    }
                }
            }
        }

        $durations = $this->GetJsonProperty('durations');
        if ($durations != []) {
            foreach ($durations as $duration) {
                if (isset($duration['condition']['rules']['variable'])) {
                    $vars = $duration['condition']['rules']['variable'];
                    foreach ($vars as $var) {
                        $variableID = $var['variableID'];
                        if (in_array($variableID, $varIDs) == false) {
                            $varIDs[] = $variableID;
                        }
                        if ($this->GetArrayElem($var, 'type', 0) == 1 /* compare with variable */) {
                            $oid = $var['value'];
                            if (in_array($oid, $varIDs) == false) {
                                $varIDs[] = $oid;
                            }
                        }
                    }
                }
            }
        }

        foreach ($varIDs as $varID) {
            if (IPS_VariableExists($varID)) {
                $this->RegisterReference($varID);
            }
        }

        $lowering_targets = $this->GetJsonProperty('lowering_targets');
        if ($lowering_targets != []) {
            foreach ($lowering_targets as $target) {
                $varID = $target['varID'];
                if (IPS_VariableExists($varID)) {
                    $this->RegisterReference($varID);
                }
            }
        }

        $propertyNames = [
            'outside_temp_varID',
            'outside_hum_varID',
            'indoor_temp_varID',
            'indoor_hum_varID',
            'air_pressure_varID',
        ];
        foreach ($propertyNames as $propertyName) {
            $varIDs[] = $this->ReadPropertyInteger($propertyName);
        }

        $this->UnregisterMessages([VM_UPDATE]);

        if ($this->CheckPrerequisites() != false) {
            $this->MaintainStatus(self::$IS_INVALIDPREREQUISITES);
            return;
        }

        if ($this->CheckUpdate() != false) {
            $this->MaintainStatus(self::$IS_UPDATEUNCOMPLETED);
            return;
        }

        if ($this->CheckConfiguration() != false) {
            $this->StopVentilation('invalid configuration');
            $this->MaintainStatus(self::$IS_INVALIDCONFIG);
            return;
        }

        $vpos = 1;

        $this->CommonMaintainVariable('ClosureState', $this->Translate('Closure state'), VARIABLETYPE_INTEGER, 'VentilationMonitoring.ClosureState', $vpos++, true, false);

        $this->CommonMaintainVariable('TriggerTime', $this->Translate('Triggering time'), VARIABLETYPE_INTEGER, '~UnixTimestamp', $vpos++, true, false);

        $monitoring_control = $this->ReadPropertyBoolean('monitoring_control');
        $this->CommonMaintainVariable('MonitorVentilation', $this->Translate('Monitor ventilation'), VARIABLETYPE_BOOLEAN, '~Switch', $vpos++, $monitoring_control, true);
        if ($monitoring_control) {
            $this->MaintainAction('MonitorVentilation', true);
        }

        $notification_control = $this->ReadPropertyBoolean('notification_control');
        $this->CommonMaintainVariable('SuspendNotification', $this->Translate('Suspend notification'), VARIABLETYPE_BOOLEAN, 'VentilationMonitoring.YesNo', $vpos++, $notification_control, true);
        if ($notification_control) {
            $this->MaintainAction('SuspendNotification', true);
        }

        $with_calculations = $this->ReadPropertyBoolean('with_calculations');
        $with_reduce_humidity = $this->ReadPropertyBoolean('with_reduce_humidity');
        $with_risk_of_mold = $this->ReadPropertyBoolean('with_risk_of_mold');

        $vpos = 10;
        $this->CommonMaintainVariable('ReduceHumidityPossible', $this->Translate('Reduce humidity possible'), VARIABLETYPE_BOOLEAN, 'VentilationMonitoring.ReduceHumidityPossible', $vpos++, $with_reduce_humidity, false);
        $this->CommonMaintainVariable('RiskOfMold', $this->Translate('Risk of mold'), VARIABLETYPE_INTEGER, 'VentilationMonitoring.RiskOfMold', $vpos++, $with_risk_of_mold, false);

        $vpos = 20;
        $with_calculations = $this->ReadPropertyBoolean('with_calculations');
        $this->CommonMaintainVariable('OutsideAbsoluteHumidity', $this->Translate('Outside absolute humidity'), VARIABLETYPE_FLOAT, 'VentilationMonitoring.AbsoluteHumidity', $vpos++, $with_calculations, false);
        $this->CommonMaintainVariable('OutsideSpecificHumidity', $this->Translate('Outside specific humidity'), VARIABLETYPE_FLOAT, 'VentilationMonitoring.SpecificHumidity', $vpos++, $with_calculations, false);
        $this->CommonMaintainVariable('OutsideDewpoint', $this->Translate('Outside dewpoint'), VARIABLETYPE_FLOAT, 'VentilationMonitoring.Dewpoint', $vpos++, $with_calculations, false);

        $this->CommonMaintainVariable('IndoorAbsoluteHumidity', $this->Translate('Indoor absolute humidity'), VARIABLETYPE_FLOAT, 'VentilationMonitoring.AbsoluteHumidity', $vpos++, $with_calculations, false);
        $this->CommonMaintainVariable('IndoorSpecificHumidity', $this->Translate('Indoor specific humidity'), VARIABLETYPE_FLOAT, 'VentilationMonitoring.SpecificHumidity', $vpos++, $with_calculations, false);
        $this->CommonMaintainVariable('IndoorDewpoint', $this->Translate('Indoor dewpoint'), VARIABLETYPE_FLOAT, 'VentilationMonitoring.Dewpoint', $vpos++, $with_calculations, false);

        $module_disable = $this->ReadPropertyBoolean('module_disable');
        if ($module_disable) {
            $this->StopVentilation('instance disabled');
            $this->MaintainStatus(IS_INACTIVE);
            return;
        }

        foreach ($varIDs as $varID) {
            if (IPS_VariableExists($varID)) {
                $this->RegisterMessage($varID, VM_UPDATE);
            }
        }

        $this->MaintainStatus(IS_ACTIVE);

        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->RestoreState();
            $this->CheckConditions();
        }
    }

    private function GetFormElements()
    {
        $formElements = $this->GetCommonFormElements('Ventilation monitoring');

        if ($this->GetStatus() == self::$IS_UPDATEUNCOMPLETED) {
            return $formElements;
        }

        $formElements[] = [
            'name'    => 'module_disable',
            'type'    => 'CheckBox',
            'caption' => 'Disable instance'
        ];

        $formElements[] = [
            'type'     => 'ExpansionPanel',
            'expanded' => false,
            'items'    => [
                [
                    'name'    => 'open_conditions',
                    'type'    => 'SelectCondition',
                    'multi'   => true,
                ],
            ],
            'caption' => 'Condition for open window detection',
        ];
        $formElements[] = [
            'type'     => 'ExpansionPanel',
            'expanded' => false,
            'items'    => [
                [
                    'name'    => 'tilt_conditions',
                    'type'    => 'SelectCondition',
                    'multi'   => true,
                ],
            ],
            'caption' => 'Condition for tilt window detection',
        ];

        $lowering_mode = $this->ReadPropertyInteger('lowering_mode');
        $formElements[] = [
            'type'     => 'ExpansionPanel',
            'expanded' => false,
            'items'    => [
                [
                    'name'    => 'monitoring_control',
                    'type'    => 'CheckBox',
                    'caption' => 'Variable to control the ventilation monitoring',
                ],
                [
                    'type'      => 'Label',
                    'caption'   => 'Initial delay',
                ],
                [
                    'type'    => 'RowLayout',
                    'items'   => [
                        [
                            'name'               => 'delay_timeunit',
                            'type'               => 'Select',
                            'options'            => $this->GetTimeunitAsOptions(),
                            'width'              => '100px',
                            'caption'            => 'Time unit',
                        ],
                        [
                            'name'               => 'delay_value',
                            'type'               => 'NumberSpinner',
                            'minimum'            => 0,
                            'width'              => '100px',
                            'caption'            => 'Fix value',
                        ],
                        [
                            'type'               => 'Label',
                            'bold'               => true,
                            'width'              => '50px',
                            'caption'            => 'or',
                        ],
                        [
                            'name'               => 'delay_varID',
                            'type'               => 'SelectVariable',
                            'validVariableTypes' => [VARIABLETYPE_INTEGER],
                            'caption'            => 'Variable',
                            'width'              => '500px',
                        ],
                    ],
                ],
                [
                    'name'    => 'heating_limit',
                    'type'    => 'NumberSpinner',
                    'digits'  => 1,
                    'minimum' => 0,
                    'maximum' => 30,
                    'suffix'  => '°C',
                    'caption' => 'Heater off above from (outside)'
                ],
                [
                    'name'     => 'lowering_mode',
                    'type'     => 'Select',
                    'options'  => [
                        [
                            'caption' => $this->Translate('Set temperatur'),
                            'value'   => self::$LOWERING_MODE_TEMP,
                        ],
                        [
                            'caption' => $this->Translate('Set trigger'),
                            'value'   => self::$LOWERING_MODE_TRIGGER,
                        ],
                        [
                            'caption' => $this->Translate('Call script'),
                            'value'   => self::$LOWERING_MODE_SCRIPT,
                        ],
                    ],
                    'onChange' => 'IPS_RequestAction(' . $this->InstanceID . ', "UpdateFormField4Lowering", $lowering_mode);',
                    'caption'  => 'Lowering mode',
                ],
                [
                    'name'    => 'lowering_temperature',
                    'type'    => 'RowLayout',
                    'items'   => [
                        [
                            'name'    => 'lowering_temp_value',
                            'type'    => 'NumberSpinner',
                            'digits'  => 1,
                            'minimum' => 0,
                            'maximum' => 30,
                            'suffix'  => '°C',
                            'width'   => '75px',
                            'caption' => 'Fix value'
                        ],
                        [
                            'type'    => 'Label',
                            'bold'    => true,
                            'width'   => '50px',
                            'caption' => 'or'
                        ],
                        [
                            'name'               => 'lowering_temp_varID',
                            'type'               => 'SelectVariable',
                            'validVariableTypes' => [VARIABLETYPE_FLOAT],
                            'caption'            => 'Variable',
                        ],
                    ],
                    'visible' => $this->LoweringFieldsIsVisible($lowering_mode, 'lowering_temperature'),
                    'caption' => 'Lowering temperatur',
                ],
                [
                    'name'    => 'lowering_temp_change',
                    'type'    => 'Select',
                    'options' => [
                        [
                            'caption' => $this->Translate('Keep lowering, use set temperature afterwards'),
                            'value'   => self::$TEMP_CHANGE_KEEP,
                        ],
                        [
                            'caption' => $this->Translate('Stop lowering the temperature'),
                            'value'   => self::$TEMP_CHANGE_STOP,
                        ],
                        [
                            'caption' => $this->Translate('Do nothing'),
                            'value'   => self::$TEMP_CHANGE_IGNORE,
                        ],
                    ],
                    'width'   => '600px',
                    'visible' => $this->LoweringFieldsIsVisible($lowering_mode, 'lowering_temp_change'),
                    'caption' => 'Behavior if the set temperature is changed during the lowering phase',
                ],
                [
                    'name'    => 'lowering_trigger',
                    'type'    => 'NumberSpinner',
                    'visible' => $this->LoweringFieldsIsVisible($lowering_mode, 'lowering_trigger'),
                    'caption' => 'Trigger value',
                ],
                [
                    'name'    => 'lowering_scriptID',
                    'type'    => 'SelectScript',
                    'visible' => $this->LoweringFieldsIsVisible($lowering_mode, 'lowering_scriptID'),
                    'caption' => 'Script to lower temperatur',
                ],
                [
                    'name'     => 'lowering_targets',
                    'type'     => 'List',
                    'rowCount' => 3,
                    'add'      => true,
                    'delete'   => true,
                    'columns'  => [
                        [
                            'name'    => 'varID',
                            'add'     => '',
                            'edit'    => [
                                'type'               => 'SelectVariable',
                                'validVariableTypes' => [VARIABLETYPE_FLOAT],
                            ],
                            'width'   => '500px',
                            'caption' => 'Variable',
                        ],
                    ],
                    'caption'  => 'Target variables',
                ],
                [
                    'name'        => 'durations',
                    'type'        => 'List',
                    'rowCount'    => 3,
                    'add'         => true,
                    'delete'      => true,
                    'changeOrder' => true,
                    'columns'     => [
                        [
                            'name'    => 'max_temp',
                            'add'     => 18,
                            'edit'    => [
                                'type'    => 'NumberSpinner',
                                'digits'  => 1,
                                'minimum' => 0,
                                'maximum' => 30,
                                'suffix'  => '°C',
                            ],
                            'width'   => '200px',
                            'caption' => 'Upper temperature limit',
                        ],
                        [
                            'name'    => 'condition',
                            'add'     => '',
                            'edit'    => [
                                'type'    => 'SelectCondition',
                                'multi'   => true,
                            ],
                            'width'   => 'auto',
                            'caption' => 'Complex condition',
                        ],
                        [
                            'name'    => 'open',
                            'add'     => 30,
                            'edit'    => [
                                'type'    => 'NumberSpinner',
                                'minimum' => 0,
                            ],
                            'width'   => '200px',
                            'caption' => 'Duration at "open"',
                        ],
                        [
                            'name'    => 'tilt',
                            'add'     => 30,
                            'edit'    => [
                                'type'    => 'NumberSpinner',
                                'minimum' => 0,
                            ],
                            'width'   => '200px',
                            'caption' => 'Duration at "tilt"',
                        ],
                        [
                            'name'    => 'duration_timeunit',
                            'add'     => self::$TIMEUNIT_MINUTES,
                            'edit'    => [
                                'type'    => 'Select',
                                'options' => $this->GetTimeunitAsOptions(),
                            ],
                            'width'   => '200px',
                            'caption' => 'Time unit',
                        ],
                    ],
                    'sort'     => [
                        'column'    => 'max_temp',
                        'direction' => 'ascending'
                    ],
                    'caption'  => 'Duration of ventilation until messaging',
                ],
            ],
            'caption' => 'Lower temperatur',
        ];

        $formElements[] = [
            'type'     => 'ExpansionPanel',
            'expanded' => false,
            'items'    => [
                [
                    'name'    => 'with_reduce_humidity',
                    'type'    => 'CheckBox',
                    'caption' => 'Provide information for "Reduce humidity possible"',
                ],
                [
                    'type'    => 'Label',
                ],
                [
                    'name'    => 'with_risk_of_mold',
                    'type'    => 'CheckBox',
                    'caption' => 'Provide information for "Risk of mold"',
                ],
                [
                    'name'    => 'thermal_resistance',
                    'type'    => 'NumberSpinner',
                    'digits'  => 3,
                    'minimum' => 0,
                    'suffix'  => 'm²*K/W',
                    'caption' => 'Total thermal resistance of outer wall',
                ],
                [
                    'name'    => 'mold_hum_min',
                    'type'    => 'NumberSpinner',
                    'digits'  => 0,
                    'minimum' => 0,
                    'maximum' => 100,
                    'suffix'  => '%',
                    'caption' => 'Minimum of air humidity for mold warning',
                ],
                [
                    'type'    => 'Label',
                    'caption' => 'See also in the expert area',
                ],
            ],
            'caption' => 'Humidity',
        ];

        $formElements[] = [
            'type'     => 'ExpansionPanel',
            'expanded' => false,
            'items'    => [
                [
                    'name'               => 'outside_temp_varID',
                    'type'               => 'SelectVariable',
                    'validVariableTypes' => [VARIABLETYPE_FLOAT],
                    'width'              => '500px',
                    'caption'            => 'Outside temperature',
                ],
                [
                    'name'               => 'outside_hum_varID',
                    'type'               => 'SelectVariable',
                    'validVariableTypes' => [VARIABLETYPE_INTEGER, VARIABLETYPE_FLOAT],
                    'width'              => '500px',
                    'caption'            => 'Outside humidity',
                ],
                [
                    'name'               => 'indoor_temp_varID',
                    'type'               => 'SelectVariable',
                    'validVariableTypes' => [VARIABLETYPE_FLOAT],
                    'width'              => '500px',
                    'caption'            => 'Indoor temperature',
                ],
                [
                    'name'               => 'indoor_hum_varID',
                    'type'               => 'SelectVariable',
                    'validVariableTypes' => [VARIABLETYPE_INTEGER, VARIABLETYPE_FLOAT],
                    'width'              => '500px',
                    'caption'            => 'Indoor humidity',
                ],
                [
                    'name'               => 'air_pressure_varID',
                    'type'               => 'SelectVariable',
                    'validVariableTypes' => [VARIABLETYPE_FLOAT],
                    'width'              => '500px',
                    'caption'            => 'Air pressure',
                ],
                [
                    'type'    => 'Label',
                ],
                [
                    'name'    => 'with_calculations',
                    'type'    => 'CheckBox',
                    'caption' => 'Create variables for calculated values'
                ],
            ],
            'caption' => 'Measured values',
        ];

        $formElements[] = [
            'type'     => 'ExpansionPanel',
            'expanded' => false,
            'items'    => [
                [
                    'name'      => 'notice_script',
                    'type'      => 'ScriptEditor',
                    'rowCount'  => 10,
                    'caption'   => 'Script to call after the specified duration has elapsed',
                ],
                [
                    'type'      => 'Label',
                    'caption'   => 'Pause until repeated notification',
                ],
                [
                    'type'    => 'RowLayout',
                    'items'   => [
                        [
                            'name'               => 'pause_timeunit',
                            'type'               => 'Select',
                            'options'            => $this->GetTimeunitAsOptions(),
                            'width'              => '100px',
                            'caption'            => 'Time unit',
                        ],
                        [
                            'name'               => 'pause_value',
                            'type'               => 'NumberSpinner',
                            'minimum'            => 0,
                            'width'              => '100px',
                            'caption'            => 'Fix value',
                        ],
                        [
                            'type'               => 'Label',
                            'bold'               => true,
                            'width'              => '50px',
                            'caption'            => 'or',
                        ],
                        [
                            'name'               => 'pause_varID',
                            'type'               => 'SelectVariable',
                            'validVariableTypes' => [VARIABLETYPE_INTEGER],
                            'caption'            => 'Variable',
                            'width'              => '500px',
                        ],
                    ],
                ],
                [
                    'type'    => 'NumberSpinner',
                    'minimum' => -1,
                    'name'    => 'max_repetitions',
                    'caption' => 'Maximum repetitions (-1=infinite)'
                ],
                [
                    'type'    => 'CheckBox',
                    'name'    => 'notification_control',
                    'caption' => 'Variable to suspend notifications',
                ],
            ],
            'caption' => 'Notification',
        ];

        $formElements[] = $this->GetPresentationFormItem();

        $formElements = array_merge($formElements, $this->GetLoggingDebugFormElements());

        return $formElements;
    }

    private function GetFormActions()
    {
        $formActions = [];

        if ($this->GetStatus() == self::$IS_UPDATEUNCOMPLETED) {
            $formActions[] = $this->GetCompleteUpdateFormAction();

            $formActions[] = $this->GetInformationFormItem();
            $formActions[] = $this->GetReferencesFormAction();

            return $formActions;
        }

        $formActions[] = [
            'type'    => 'Button',
            'caption' => 'Check conditions',
            'onClick' => 'IPS_RequestAction(' . $this->InstanceID . ', "CheckConditions", "");',
        ];

        $expert_items = [];

        $expert_items[] = $this->GetInstallVarProfilesFormItem();

        $outside_temp = 0;
        $indoor_temp = 0;
        $outside_temp_varID = $this->ReadPropertyInteger('outside_temp_varID');
        if (IPS_VariableExists($outside_temp_varID)) {
            $outside_temp = GetValueFloat($outside_temp_varID);
        }
        $indoor_temp_varID = $this->ReadPropertyInteger('indoor_temp_varID');
        if (IPS_VariableExists($indoor_temp_varID)) {
            $indoor_temp = GetValueFloat($indoor_temp_varID);
        }

        $calc_item = [
            'type'    => 'RowLayout',
            'items'   => [
                [
                    'type'    => 'NumberSpinner',
                    'digits'  => 1,
                    'minimum' => -30,
                    'maximum' => 40,
                    'value'   => $outside_temp,
                    'suffix'  => '°C',
                    'name'	   => 'outside_temp',
                    'caption' => 'Outside temperature',
                ],
                [
                    'type'    => 'NumberSpinner',
                    'digits'  => 1,
                    'minimum' => 0,
                    'maximum' => 40,
                    'value'   => $indoor_temp,
                    'suffix'  => '°C',
                    'name'	   => 'indoor_temp',
                    'caption' => 'Indoor temperature',
                ],
                [
                    'type'    => 'NumberSpinner',
                    'digits'  => 1,
                    'minimum' => -30,
                    'maximum' => 40,
                    'suffix'  => '°C',
                    'name'	   => 'wall_temp',
                    'caption' => 'Outer wall temperature on the inner side',
                ],
                [
                    'type'    => 'Button',
                    'caption' => 'Calculate thermal resistance',
                    'onClick' => 'IPS_RequestAction(' . $this->InstanceID . ', "CalcThermalResistance", json_encode(["outside_temp" => $outside_temp, "indoor_temp" => $indoor_temp, "wall_temp" => $wall_temp]));',
                ],
            ],
        ];

        $values = $this->GetAllValues();
        $varnames = [
            'OutsideTemperature'      => ['Outside temperature', ' °C'],
            'OutsideHumidity'         => ['Outside humidity', ' %'],
            'OutsideAbsoluteHumidity' => ['Outside absolute humidity', ' g/m³'],
            'OutsideSpecificHumidity' => ['Outside specific humidity', ' g/kg'],
            'OutsideDewpoint'         => ['Outside dewpoint', ' °C'],
            'IndoorTemperature'       => ['Indoor temperature', ' °C'],
            'IndoorHumidity'          => ['Indoor humidity', ' %'],
            'IndoorAbsoluteHumidity'  => ['Indoor absolute humidity', ' g/m³'],
            'IndoorSpecificHumidity'  => ['Indoor specific humidity', ' g/kg'],
            'IndoorDewpoint'          => ['Indoor dewpoint', ' °C'],
            'WallTemperature'         => ['Wall temperature on the inner side', ' °C'],
            'AirPressure'             => ['Air pressure', ' mbar'],
        ];

        $vars_rows = [];
        foreach ($varnames as $varname => $opts) {
            if (isset($values[$varname]) == false) {
                continue;
            }
            $vars_rows[] = [
                'varname'  => $this->Translate($opts[0]),
                'varvalue' => $values[$varname] . $opts[1],
            ];
        }

        $expert_items[] = [
            'type'     => 'List',
            'columns'  => [
                [
                    'name'     => 'varname',
                    'width'    => '400px',
                    'caption'  => 'Name',
                ],
                [
                    'name'     => 'varvalue',
                    'width'    => 'auto',
                    'caption'  => 'Value',
                ],
            ],
            'add'      => false,
            'delete'   => false,
            'rowCount' => $this->FormRowCount($vars_rows),
            'values'   => $vars_rows,
            'caption'  => 'internal informations',
        ];

        $temp_rows = [];

        $lowering_targets = $this->GetJsonProperty('lowering_targets');
        $jstate = $this->GetState();
        $this->SendDebug(__FUNCTION__, 'state=' . print_r($jstate, true), 0);
        if ($lowering_targets != []) {
            foreach ($lowering_targets as $target) {
                $varID = $target['varID'];
                if (IPS_VariableExists($varID) == false) {
                    continue;
                }
                $name = IPS_GetLocation($varID);
                $current = GetValue($varID);
                if (is_numeric($current)) {
                    $current .= ' °C';
                }
                $saved = $jstate['save'][$varID] ?? '';
                if (is_numeric($saved)) {
                    $saved .= ' °C';
                }
                $temp_rows[] = [
                    'name'     => $name,
                    'current'  => $current,
                    'saved'    => $saved,
                ];
            }
        }

        if ($temp_rows != []) {
            $expert_items[] = [
                'type'     => 'List',
                'columns'  => [
                    [
                        'name'     => 'name',
                        'width'    => 'auto',
                        'caption'  => 'Name',
                    ],
                    [
                        'name'     => 'current',
                        'width'    => '200px',
                        'caption'  => 'current',
                    ],
                    [
                        'name'     => 'saved',
                        'width'    => '200px',
                        'caption'  => 'saved',
                    ],
                ],
                'add'      => false,
                'delete'   => false,
                'rowCount' => $this->FormRowCount($temp_rows),
                'values'   => $temp_rows,
                'caption'  => 'temperature values',
            ];
        }

        $formActions[] = [
            'type'      => 'ExpansionPanel',
            'caption'   => 'Expert area',
            'expanded'  => false,
            'items'     => $expert_items,
        ];

        $formActions[] = [
            'type'      => 'ExpansionPanel',
            'caption'   => 'Test area',
            'expanded'  => false,
            'items'     => [
                [
                    'type'    => 'TestCenter',
                ],
            ]
        ];

        $formActions[] = $this->GetReferencesFormAction();
        $formActions[] = $this->GetModuleActivityFormAction();

        return $formActions;
    }

    private function LoweringFieldsIsVisible($mode, $field)
    {
        $visible_flds = [];
        switch ($mode) {
            case self::$LOWERING_MODE_TEMP:
                $visible_flds = [
                    'lowering_temperature',
                    'lowering_temp_change',
                ];
                break;
            case self::$LOWERING_MODE_TRIGGER:
                $visible_flds = [
                    'lowering_trigger',
                ];
                break;
            case self::$LOWERING_MODE_SCRIPT:
                $visible_flds = [
                    'lowering_scriptID',
                ];
                break;
        }
        return in_array($field, $visible_flds);
    }

    private function LocalRequestAction($ident, $value)
    {
        $r = true;
        switch ($ident) {
            case 'CheckConditions':
                $this->CheckConditions();
                break;
            case 'CheckTimer':
                $this->CheckTimer();
                break;
            case 'RestoreState':
                $this->RestoreState();
                $this->CheckConditions();
                break;
            case 'StopVentilation':
                $this->StopVentilation('instance disabled');
                break;
            case 'UpdateFormField4Lowering':
                $fields = [
                    'lowering_temperature',
                    'lowering_temp_change',
                    'lowering_trigger',
                    'lowering_scriptID',
                ];
                foreach ($fields as $field) {
                    $b = $this->LoweringFieldsIsVisible($value, $field);
                    $this->UpdateFormField($field, 'visible', $b);
                }
                break;
            case 'CalcThermalResistance':
                $this->CalcThermalResistance($value);
                break;
            default:
                $r = false;
                break;
        }
        return $r;
    }

    public function RequestAction(string $ident, mixed $value): void
    {
        if ($this->LocalRequestAction($ident, $value)) {
            return;
        }
        if ($this->CommonRequestAction($ident, $value)) {
            return;
        }

        if ($this->GetStatus() == IS_INACTIVE) {
            $this->SendDebug(__FUNCTION__, $this->GetStatusText() . ' => skip', 0);
            return;
        }

        $this->SendDebug(__FUNCTION__, 'ident=' . $ident . ', value=' . $value, 0);

        $r = false;
        switch ($ident) {
            case 'MonitorVentilation':
                $this->SetValue($ident, $value);
                $this->CheckConditions();
                break;
            case 'SuspendNotification':
                $r = true;
                break;
            default:
                $this->SendDebug(__FUNCTION__, 'invalid ident ' . $ident, 0);
                break;
        }
        if ($r) {
            $this->SetValue($ident, $value);
        }
    }

    private function MonitorTemperature($enable)
    {
        $lowering_mode = $this->ReadPropertyInteger('lowering_mode');
        if ($lowering_mode == self::$LOWERING_MODE_TEMP) {
            $lowering_targets = $this->GetJsonProperty('lowering_targets');
            if ($lowering_targets != []) {
                foreach ($lowering_targets as $target) {
                    $varID = $target['varID'];
                    if (IPS_VariableExists($varID)) {
                        if ($enable) {
                            $this->RegisterMessage($varID, VM_UPDATE);
                        } else {
                            $this->UnregisterMessage($varID, VM_UPDATE);
                        }
                    }
                }
            }
        }
    }

    private function AdjustTemperature($lower, &$jstate)
    {
        if ($lower) {
            $save = [];
            $lowering_targets = $this->GetJsonProperty('lowering_targets');
            if ($lowering_targets != []) {
                foreach ($lowering_targets as $target) {
                    $varID = $target['varID'];
                    if (IPS_VariableExists($varID)) {
                        $save[$varID] = GetValue($varID);
                    }
                }
                $lowering_mode = $this->ReadPropertyInteger('lowering_mode');
                switch ($lowering_mode) {
                    case self::$LOWERING_MODE_TEMP:
                        $varID = $this->ReadPropertyInteger('lowering_temp_varID');
                        if (IPS_VariableExists($varID)) {
                            $val = GetValueFloat($varID);
                        } else {
                            $val = $this->ReadPropertyFloat('lowering_temp_value');
                        }
                        foreach ($lowering_targets as $target) {
                            $varID = $target['varID'];
                            if (IPS_VariableExists($varID)) {
                                if (GetValueFloat($varID) != $val) {
                                    $r = @RequestAction($varID, $val);
                                    $this->SendDebug(__FUNCTION__, 'RequestAction(' . $varID . ' ' . IPS_GetLocation($varID) . ', ' . $val . ') => ' . $r, 0);
                                }
                            }
                        }
                        break;
                    case self::$LOWERING_MODE_TRIGGER:
                        $val = $this->ReadPropertyInteger('lowering_trigger');
                        foreach ($lowering_targets as $target) {
                            $varID = $target['varID'];
                            if (IPS_VariableExists($varID)) {
                                $r = @RequestAction($varID, $val);
                                $this->SendDebug(__FUNCTION__, 'RequestAction(' . $varID . ' ' . IPS_GetLocation($varID) . ', ' . $val . ') => ' . $r, 0);
                            }
                        }
                        break;
                    case self::$LOWERING_MODE_SCRIPT:
                        $lowering_scriptID = $this->ReadPropertyInteger('lowering_scriptID');
                        if (IPS_ScriptExists($lowering_scriptID)) {
                            $params = [
                                'lower'      => $lower,
                                'save'       => json_encode($save),
                                'instanceID' => $this->InstanceID,
                            ];
                            @$r = IPS_RunScriptWaitEx($lowering_scriptID, $params);
                            $this->SendDebug(__FUNCTION__, 'IPS_RunScriptWaitEx(' . $lowering_scriptID . ', ' . print_r($params, true) . ') ' . ($r ? 'succeed' : 'failed'), 0);
                            if ($r != false) {
                                @$j = json_decode($r, true);
                                if ($j != false) {
                                    $this->SendDebug(__FUNCTION__, 'result=' . print_r($j, true), 0);
                                    if (isset($j['save'])) {
                                        $save = $j['save'];
                                    }
                                }
                            }
                        }
                        break;
                }
            }
            $jstate['save'] = $save;
            $jstate['step'] = 'lowered';
            $jstate['repetition'] = 0;
            $this->SendDebug(__FUNCTION__, 'saved=' . print_r($save, true), 0);
        } else {
            $save = $jstate['save'] ?? [];
            $lowering_mode = $this->ReadPropertyInteger('lowering_mode');
            switch ($lowering_mode) {
                case self::$LOWERING_MODE_TEMP:
                    foreach ($save as $varID => $val) {
                        if (IPS_VariableExists($varID)) {
                            if (GetValueFloat($varID) != $val) {
                                $r = @RequestAction($varID, $val);
                                $this->SendDebug(__FUNCTION__, 'RequestAction(' . $varID . ' ' . IPS_GetLocation($varID) . ', ' . $val . ') => ' . $r, 0);
                            }
                        }
                    }
                    break;
                case self::$LOWERING_MODE_TRIGGER:
                    foreach ($save as $varID => $val) {
                        if (IPS_VariableExists($varID)) {
                            $r = @RequestAction($varID, $val);
                            $this->SendDebug(__FUNCTION__, 'RequestAction(' . $varID . ' ' . IPS_GetLocation($varID) . ', ' . $val . ') => ' . $r, 0);
                        }
                    }
                    break;
                case self::$LOWERING_MODE_SCRIPT:
                    $lowering_scriptID = $this->ReadPropertyInteger('lowering_scriptID');
                    if (IPS_ScriptExists($lowering_scriptID)) {
                        $params = [
                            'lower'      => $lower,
                            'save'       => json_encode($save),
                            'instanceID' => $this->InstanceID,
                        ];
                        @$r = IPS_RunScriptWaitEx($lowering_scriptID, $params);
                        $this->SendDebug(__FUNCTION__, 'IPS_RunScriptWaitEx(' . $lowering_scriptID . ', ' . print_r($params, true) . ') ' . ($r ? 'succeed' : 'failed'), 0);
                        if ($r != false) {
                            @$j = json_decode($r, true);
                            if ($j != false) {
                                $this->SendDebug(__FUNCTION__, 'result=' . print_r($j, true), 0);
                                if (isset($j['save'])) {
                                    $save = $j['save'];
                                }
                            }
                        }
                    }
                    break;
            }
            $this->SendDebug(__FUNCTION__, 'resumed=' . print_r($save, true), 0);
            $jstate['save'] = [];
            $jstate['step'] = 'inactive';
        }
    }

    private function CheckConditions()
    {
        if ($this->CheckStatus() == self::$STATUS_INVALID) {
            $this->SendDebug(__FUNCTION__, $this->GetStatusText() . ' => skip', 0);
            return;
        }

        if (IPS_SemaphoreEnter($this->SemaphoreID, self::$semaphoreTM) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to lock sempahore ' . $this->SemaphoreID, 0);
            return;
        }

        $is_open = false;
        $is_tilt = false;
        $conditionS = '';

        $open_conditions = $this->ReadPropertyString('open_conditions');
        if ($this->GetJsonProperty('open_conditions') != []) {
            $is_open = IPS_IsConditionPassing($open_conditions);
            $conditionS .= 'open-conditions ' . ($is_open ? 'passed' : 'blocked');
        } else {
            $conditionS .= 'no open-conditions';
        }

        $conditionS .= ', ';

        $tilt_conditions = $this->ReadPropertyString('tilt_conditions');
        if ($this->GetJsonProperty('tilt_conditions') != []) {
            $is_tilt = IPS_IsConditionPassing($tilt_conditions);
            $conditionS .= 'tilt-conditions ' . ($is_tilt ? 'passed' : 'blocked');
        } else {
            $conditionS .= 'no tilt-conditions';
        }

        if ($is_open) {
            $closureState = self::$CLOSURE_STATE_OPEN;
        } elseif ($is_tilt) {
            $closureState = self::$CLOSURE_STATE_TILT;
        } else {
            $closureState = self::$CLOSURE_STATE_CLOSE;
        }

        $oldClosureState = $this->GetValue('ClosureState');
        $oldTriggerTime = $this->GetValue('TriggerTime');

        $jstate = $this->GetState();
        $this->SendDebug(__FUNCTION__, 'old state=' . print_r($jstate, true), 0);

        $monitoring_control = $this->ReadPropertyBoolean('monitoring_control');
        $loweringEnabled = $monitoring_control ? $this->GetValue('MonitorVentilation') : true;

        $heating_limit = $this->ReadPropertyFloat('heating_limit');
        $varID = $this->ReadPropertyInteger('outside_temp_varID');
        $outside_temp = IPS_VariableExists($varID) ? GetValueFloat($varID) : 0;
        if ($heating_limit < $outside_temp) {
            $loweringEnabled = false;
        }

        $duration = $this->CalcDuration();

        $this->SendDebug(__FUNCTION__, $conditionS . ' => closureState=' . $closureState . ', enabled=' . $this->bool2str($loweringEnabled), 0);

        if ($loweringEnabled) {
            if (($closureState != $oldClosureState) || ($oldTriggerTime == 0 && $closureState != self::$CLOSURE_STATE_CLOSE)) {
                $oldClosureStateS = $this->GetValueFormatted('ClosureState');

                $this->SetValue('ClosureState', $closureState);
                $this->SetValue('TriggerTime', $closureState == self::$CLOSURE_STATE_CLOSE ? 0 : time());

                $closureStateS = $this->GetValueFormatted('ClosureState');
                $conditionS .= ': closureState=' . $closureStateS . ' (old=' . $oldClosureStateS . ')';

                if ($closureState != self::$CLOSURE_STATE_CLOSE) {
                    $varID = $this->ReadPropertyInteger('delay_varID');
                    if (IPS_VariableExists($varID)) {
                        $tval = GetValueInteger($varID);
                    } else {
                        $tval = $this->ReadPropertyInteger('delay_value');
                    }
                    if ($tval > 0) {
                        $unit = $this->ReadPropertyInteger('delay_timeunit');
                        $sec = $this->CalcByTimeunit($unit, $tval);
                        $tvS = $tval . $this->Timeunit2Suffix($unit);
                        $msg = $conditionS . ', started with delay of ' . $tvS;
                        $jstate['step'] = 'delay';
                        $jstate['duration'] = 0;
                        $this->SetCheckTimer($sec, $jstate);
                        $this->SendDebug(__FUNCTION__, 'new state=' . print_r($jstate, true), 0);
                        $this->WriteAttributeString('state', json_encode($jstate));
                    } else {
                        if ($duration > 0) {
                            $msg = $conditionS . ', started ventilation phase of ' . $duration . 's';
                        } else {
                            $msg = $conditionS . ', started ventilation phase with no duration';
                        }
                        $jstate['duration'] = $duration;
                        $this->AdjustTemperature(true, $jstate);
                        $this->SetCheckTimer($duration, $jstate);
                        $this->SendDebug(__FUNCTION__, 'new state=' . print_r($jstate, true), 0);
                        $this->WriteAttributeString('state', json_encode($jstate));
                        $this->MonitorTemperature(true);
                    }
                } else {
                    if (($jstate['step'] ?? '') != 'inactive') {
                        $msg = $conditionS . ' => stop timer';
                        $jstate['duration'] = 0;
                        $this->MonitorTemperature(false);
                        $this->AdjustTemperature(false, $jstate);
                        $this->SetCheckTimer(0, $jstate);
                        $this->SendDebug(__FUNCTION__, 'new state=' . print_r($jstate, true), 0);
                        $this->WriteAttributeString('state', json_encode($jstate));
                    } else {
                        $msg = $conditionS . ' => no timer';
                        $this->MaintainTimer('CheckTimer', 0);
                    }
                }

                $this->SendDebug(__FUNCTION__, $msg, 0);
                $this->AddModuleActivity($msg);
            } elseif ($closureState != self::$CLOSURE_STATE_CLOSE) {
                $lowering_mode = $this->ReadPropertyInteger('lowering_mode');
                if ($lowering_mode == self::$LOWERING_MODE_TEMP) {
                    $lowering_targets = $this->GetJsonProperty('lowering_targets');
                    if ($lowering_targets != []) {
                        $varID = $this->ReadPropertyInteger('lowering_temp_varID');
                        if (IPS_VariableExists($varID)) {
                            $val = GetValueFloat($varID);
                        } else {
                            $val = $this->ReadPropertyFloat('lowering_temp_value');
                        }
                        $changed_varIDs = [];
                        foreach ($lowering_targets as $target) {
                            $varID = $target['varID'];
                            if (IPS_VariableExists($varID)) {
                                if (GetValue($varID) != $val) {
                                    $changed_varIDs[] = $varID;
                                }
                            }
                        }
                        if ($changed_varIDs != []) {
                            $lowering_temp_change = $this->ReadPropertyInteger('lowering_temp_change');
                            switch ($lowering_temp_change) {
                                case self::$TEMP_CHANGE_KEEP:
                                    $this->MonitorTemperature(false);
                                    foreach ($changed_varIDs as $varID) {
                                        if (GetValueFloat($varID) != $val) {
                                            $jstate['save'][$varID] = GetValue($varID);
                                            $r = @RequestAction($varID, $val);
                                            $this->SendDebug(__FUNCTION__, 'RequestAction(' . $varID . ' ' . IPS_GetLocation($varID) . ', ' . $val . ') => ' . $r, 0);
                                        }
                                    }
                                    $this->SendDebug(__FUNCTION__, 'new state=' . print_r($jstate, true), 0);
                                    $this->WriteAttributeString('state', json_encode($jstate));
                                    $msg = 'changed set temperature of variable(s) ' . implode(',', $changed_varIDs) . ' => adjust saved values';
                                    $this->AddModuleActivity($msg);
                                    $this->MonitorTemperature(true);
                                    break;
                                case self::$TEMP_CHANGE_STOP:
                                    foreach ($changed_varIDs as $varID) {
                                        if (GetValueFloat($varID) != $val) {
                                            $jstate['save'][$varID] = GetValue($varID);
                                        }
                                    }
                                    $this->MonitorTemperature(false);
                                    $this->AdjustTemperature(false, $jstate);
                                    $jstate['duration'] = 0;
                                    $this->SetCheckTimer(0, $jstate);
                                    $this->SendDebug(__FUNCTION__, 'new state=' . print_r($jstate, true), 0);
                                    $this->WriteAttributeString('state', json_encode($jstate));
                                    $msg = 'changed set temperature of variable(s) ' . implode(',', $changed_varIDs) . ' => stop timer';
                                    $this->AddModuleActivity($msg);
                                    break;
                                case self::$TEMP_CHANGE_IGNORE:
                                    $this->SendDebug(__FUNCTION__, 'ignore change of set temperature', 0);
                                    break;
                            }
                        }
                    }
                }
            }
        } else {
            $this->SetValue('ClosureState', $closureState);
            if ($oldTriggerTime) {
                $msg = $conditionS . ', monitoring disabled => stop timer';
                $this->SetValue('TriggerTime', 0);
                $this->MonitorTemperature(false);
                $this->AdjustTemperature(false, $jstate);
                $jstate['duration'] = 0;
                $this->SetCheckTimer(0, $jstate);
                $this->SendDebug(__FUNCTION__, 'new state=' . print_r($jstate, true), 0);
                $this->WriteAttributeString('state', json_encode($jstate));
                $this->SendDebug(__FUNCTION__, $msg, 0);
                $this->AddModuleActivity($msg);
            }
        }

        IPS_SemaphoreLeave($this->SemaphoreID);

        $values = $this->GetAllValues();

        $with_calculations = $this->ReadPropertyBoolean('with_calculations');
        if ($with_calculations) {
            $varnames = [
                'OutsideAbsoluteHumidity',
                'OutsideDewpoint',
                'OutsideSpecificHumidity',
                'IndoorAbsoluteHumidity',
                'IndoorSpecificHumidity',
                'IndoorDewpoint',
            ];
            foreach ($varnames as $varname) {
                if (isset($values[$varname]) == false) {
                    continue;
                }
                $this->SetValue($varname, $values[$varname]);
            }
        }

        $with_reduce_humidity = $this->ReadPropertyBoolean('with_reduce_humidity');
        if ($with_reduce_humidity) {
            $varnames = [
                'ReduceHumidityPossible',
            ];
            foreach ($varnames as $varname) {
                if (isset($values[$varname]) == false) {
                    continue;
                }
                $this->SetValue($varname, $values[$varname]);
            }
        }

        $with_risk_of_mold = $this->ReadPropertyBoolean('with_risk_of_mold');
        if ($with_risk_of_mold) {
            $varnames = [
                'RiskOfMold',
            ];
            foreach ($varnames as $varname) {
                if (isset($values[$varname]) == false) {
                    continue;
                }
                $this->SetValue($varname, $values[$varname]);
            }
        }
    }

    private function CheckTimer()
    {
        if ($this->CheckStatus() == self::$STATUS_INVALID) {
            $this->SendDebug(__FUNCTION__, $this->GetStatusText() . ' => skip', 0);
            $this->MaintainTimer('CheckTimer', 0);
            return;
        }

        if (IPS_SemaphoreEnter($this->SemaphoreID, self::$semaphoreTM) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to lock sempahore ' . $this->SemaphoreID, 0);
            return;
        }

        $jstate = $this->GetState();
        $this->SendDebug(__FUNCTION__, 'old state=' . print_r($jstate, true), 0);

        // Benachrichtigungen erst nach Verlassen der Semaphore ausführen, damit ein lange laufendes Script keine Fenster-Ereignisse blockiert
        $notifications = [];

        $duration = $this->CalcDuration();

        $closureState = $this->GetValue('ClosureState');
        $msg = 'closureState=' . $this->GetValueFormatted('ClosureState');
        if ($closureState != self::$CLOSURE_STATE_CLOSE) {
            $step = $jstate['step'] ?? '';
            if ($step == '' || $step == 'delay') {
                if ($step == 'delay') {
                    $sec = 0;
                    $varID = $this->ReadPropertyInteger('delay_varID');
                    if (IPS_VariableExists($varID)) {
                        $tval = GetValueInteger($varID);
                    } else {
                        $tval = $this->ReadPropertyInteger('delay_value');
                    }
                    if ($tval > 0) {
                        $unit = $this->ReadPropertyInteger('delay_timeunit');
                        $sec = $this->CalcByTimeunit($unit, $tval);
                    }
                    if ($duration > $sec) {
                        $duration -= $sec;
                    }
                }
                if ($duration > 0) {
                    $msg .= ', started ventilation phase of ' . $duration . 's';
                } else {
                    $msg .= ', started ventilation phase with no duration';
                }
                $this->AdjustTemperature(true, $jstate);
                $jstate['duration'] = $duration;
                $this->SetCheckTimer($duration, $jstate);
                $this->SendDebug(__FUNCTION__, 'new state=' . print_r($jstate, true), 0);
                $this->WriteAttributeString('state', json_encode($jstate));
                $this->MonitorTemperature(true);

                $with_reduce_humidity = $this->ReadPropertyBoolean('with_reduce_humidity');
                $this->SendDebug(__FUNCTION__, 'with_reduce_humidity=' . $this->bool2str($with_reduce_humidity), 0);
                if ($with_reduce_humidity) {
                    $reducePossible = $this->GetValue('ReduceHumidityPossible');
                    $this->SendDebug(__FUNCTION__, 'reducePossible=' . $this->bool2str($reducePossible), 0);
                    if ($reducePossible == false) {
                        $notice_script = $this->ReadPropertyString('notice_script');
                        if ($notice_script != false) {
                            $params = [
                                'instanceID'   => $this->InstanceID,
                                'reason'       => 'ReduceHumidityImpossible',
                                'ClosureState' => $this->GetValueFormatted('ClosureState'),
                            ];

                            $params = array_merge($params, $this->GetAllValues());

                            $notifications[] = [$notice_script, $params];
                        }
                    }
                }
            } else {
                if ($duration > 0) {
                    $notice_script = $this->ReadPropertyString('notice_script');
                    if ($notice_script != false) {
                        $notification_control = $this->ReadPropertyBoolean('notification_control');
                        $notificationSuspended = $notification_control ? $this->GetValue('SuspendNotification') : false;
                        if ($notificationSuspended) {
                            $msg .= ', notification suspended';
                        } else {
                            $msg .= ', make notification';

                            $triggerTime = $this->GetValue('TriggerTime');
                            $params = [
                                'instanceID'   => $this->InstanceID,
                                'reason'       => 'Duration',
                                'TriggerTime'  => $triggerTime,
                                'duration'     => ($triggerTime ? $this->seconds2duration(time() - $triggerTime) : ''),
                                'ClosureState' => $this->GetValueFormatted('ClosureState'),
                            ];

                            $lowering_targets = $this->GetJsonProperty('lowering_targets');
                            if ($lowering_targets != []) {
                                $targets = [];
                                foreach ($lowering_targets as $target) {
                                    $varID = $target['varID'];
                                    if (IPS_VariableExists($varID)) {
                                        $targets[] = $varID;
                                    }
                                }
                                $params['targets'] = implode(',', $targets);
                            }

                            $params = array_merge($params, $this->GetAllValues());

                            $notifications[] = [$notice_script, $params];

                            $jstate['step'] = 'notified';
                        }

                        $sec = 0;
                        $max_repetitions = $this->ReadPropertyInteger('max_repetitions');
                        if ($max_repetitions != 0) {
                            $varID = $this->ReadPropertyInteger('pause_varID');
                            if (IPS_VariableExists($varID)) {
                                $tval = GetValueInteger($varID);
                            } else {
                                $tval = $this->ReadPropertyInteger('pause_value');
                            }
                            if ($tval > 0) {
                                $repetition = $jstate['repetition'] ?? 0;
                                $repetition++;
                                if ($max_repetitions == -1 || $repetition <= $max_repetitions) {
                                    $jstate['repetition'] = $repetition;
                                    $unit = $this->ReadPropertyInteger('pause_timeunit');
                                    $sec = $this->CalcByTimeunit($unit, $tval);
                                    $tvS = $tval . $this->Timeunit2Suffix($unit);
                                    $msg .= ', repeat notification after ' . $tvS;
                                }
                            }
                        }

                        $jstate['duration'] = 0;
                        $this->SetCheckTimer($sec, $jstate);
                        $this->SendDebug(__FUNCTION__, 'new state=' . print_r($jstate, true), 0);
                        $this->WriteAttributeString('state', json_encode($jstate));
                    } else {
                        $this->SendDebug(__FUNCTION__, 'no notice-script', 0);
                        $this->SetCheckTimer(0, $jstate);
                        $this->WriteAttributeString('state', json_encode($jstate));
                    }
                } else {
                    $this->SendDebug(__FUNCTION__, 'no duration defined', 0);
                    $this->SetCheckTimer(0, $jstate);
                    $this->WriteAttributeString('state', json_encode($jstate));
                }
            }
        } else {
            if (($jstate['step'] ?? '') != 'inactive') {
                $msg .= ' => stop timer';
                $this->MonitorTemperature(false);
                $this->AdjustTemperature(false, $jstate);
                $jstate['duration'] = 0;
                $this->SetCheckTimer(0, $jstate);
                $this->SendDebug(__FUNCTION__, 'new state=' . print_r($jstate, true), 0);
                $this->WriteAttributeString('state', json_encode($jstate));
            } else {
                $msg .= ' => clear timer';
                $this->MaintainTimer('CheckTimer', 0);
            }
        }

        IPS_SemaphoreLeave($this->SemaphoreID);

        $this->SendDebug(__FUNCTION__, $msg, 0);
        $this->AddModuleActivity($msg);

        foreach ($notifications as $notification) {
            list($notice_script, $params) = $notification;
            @$r = IPS_RunScriptTextWaitEx($notice_script, $params);
            $this->SendDebug(__FUNCTION__, 'script("...", ' . print_r($params, true) . ' => ' . $r, 0);
        }
    }

    private function CalcThermalResistance($params)
    {
        $this->SendDebug(__FUNCTION__, 'params=' . print_r($params, true), 0);
        $jparams = @json_decode($params, true);

        if (isset($jparams['outside_temp']) == false) {
            $msg = $this->Translate('missing outside temperature');
            $this->PopupMessage($msg);
            return;
        }
        $outside_temp = (float) $jparams['outside_temp'];

        if (isset($jparams['indoor_temp']) == false) {
            $msg = $this->Translate('missing indoor temperature');
            $this->PopupMessage($msg);
            return;
        }
        $indoor_temp = (float) $jparams['indoor_temp'];

        if (isset($jparams['wall_temp']) == false) {
            $msg = $this->Translate('missing wall temperature');
            $this->PopupMessage($msg);
            return;
        }
        $wall_temp = (float) $jparams['wall_temp'];

        @$Rges = 0.13 * (($outside_temp - $indoor_temp) / ($wall_temp - $indoor_temp));
        if (is_float($Rges) == false || is_infinite($Rges) || is_nan($Rges)) {
            $msg = $this->Translate('The value is not calculable');
            $this->PopupMessage($msg);
            return;
        }

        $Rges = round($Rges * 1000) / 1000;

        $msg = $this->Translate('The total thermal resistance of the wall is') . ' ' . $Rges . ' m²*K/W';
        $this->PopupMessage($msg);
    }

    private function CalcDuration()
    {
        $sec = 0;

        $state = $this->GetValue('ClosureState') == self::$CLOSURE_STATE_TILT ? 'tilt' : 'open';

        $durations = $this->GetJsonProperty('durations');
        if ($durations != []) {
            $varID = $this->ReadPropertyInteger('outside_temp_varID');
            $temp = IPS_VariableExists($varID) ? GetValueFloat($varID) : 0;
            $match = false;
            foreach ($durations as $duration) {
                $passed = true;
                if ($passed) {
                    $condition = (string) ($duration['condition'] ?? '');
                    if (@json_decode($condition, true) != false) {
                        $passed = IPS_IsConditionPassing($condition);
                        $this->SendDebug(__FUNCTION__, 'condition passed=' . $this->bool2str($passed), 0);
                    }
                }
                if ($passed) {
                    if (IPS_VariableExists($varID)) {
                        $passed = $temp <= $duration['max_temp'];
                        $this->SendDebug(__FUNCTION__, 'max_temp=' . $duration['max_temp'] . ', passed=' . $this->bool2str($passed), 0);
                    }
                }
                if ($passed) {
                    $sec = $this->CalcByTimeunit($duration['duration_timeunit'], $duration[$state]);
                    $match = true;
                    break;
                }
            }
            /*
            if ($match == false) {
                if (count($durations) > 0) {
                    $duration = $durations[0];
                    $sec = $this->CalcByTimeunit($duration['duration_timeunit'], $duration[$state]);
                }
            }
             */
        }

        $this->SendDebug(__FUNCTION__, 'duration=' . $sec . 's', 0);
        return $sec;
    }

    private function GetAllValues()
    {
        $values = [];

        $outside_temp_varID = $this->ReadPropertyInteger('outside_temp_varID');
        $outside_hum_varID = $this->ReadPropertyInteger('outside_hum_varID');
        $indoor_temp_varID = $this->ReadPropertyInteger('indoor_temp_varID');
        $indoor_hum_varID = $this->ReadPropertyInteger('indoor_hum_varID');
        $air_pressure_varID = $this->ReadPropertyInteger('air_pressure_varID');
        $thermal_resistance = $this->ReadPropertyFloat('thermal_resistance');
        $mold_hum_min = $this->ReadPropertyFloat('mold_hum_min');

        $outside_temp = null;
        $outside_hum = null;
        $outside_specific_hum = null;
        $indoor_temp = null;
        $indoor_hum = null;
        $indoor_dewpoint = null;
        $indoor_specific_hum = null;
        $air_pressure = null;

        if (IPS_VariableExists($air_pressure_varID)) {
            $air_pressure = GetValueFloat($air_pressure_varID);
        }

        if (IPS_VariableExists($outside_temp_varID)) {
            $outside_temp = GetValueFloat($outside_temp_varID);
            $values['OutsideTemperature'] = $outside_temp;
        }

        if ($outside_temp !== null && IPS_VariableExists($outside_hum_varID)) {
            $outside_hum = (float) GetValue($outside_hum_varID);
            $values['OutsideHumidity'] = $outside_hum;

            // bei 0 % Feuchte sind Taupunkt und Feuchte nicht berechenbar (log(0))
            if ($outside_hum > 0) {
                $values['OutsideAbsoluteHumidity'] = $this->CalcAbsoluteHumidity($outside_temp, $outside_hum);
                $values['OutsideDewpoint'] = $this->CalcDewpoint($outside_temp, $outside_hum);

                if ($air_pressure !== null) {
                    $values['AirPressure'] = $air_pressure;
                    $outside_specific_hum = $this->CalcSpecificHumidity($outside_temp, $outside_hum, $air_pressure);
                    $values['OutsideSpecificHumidity'] = $outside_specific_hum;
                }
            }
        }

        if (IPS_VariableExists($indoor_temp_varID) && IPS_VariableExists($indoor_hum_varID)) {
            $indoor_temp = GetValueFloat($indoor_temp_varID);
            $values['IndoorTemperature'] = $indoor_temp;

            $indoor_hum = (float) GetValue($indoor_hum_varID);
            $values['IndoorHumidity'] = $indoor_hum;

            if ($indoor_hum > 0) {
                $values['IndoorAbsoluteHumidity'] = $this->CalcAbsoluteHumidity($indoor_temp, $indoor_hum);
                $indoor_dewpoint = $this->CalcDewpoint($indoor_temp, $indoor_hum);
                $values['IndoorDewpoint'] = $indoor_dewpoint;

                if ($air_pressure !== null) {
                    $values['AirPressure'] = $air_pressure;
                    $indoor_specific_hum = $this->CalcSpecificHumidity($indoor_temp, $indoor_hum, $air_pressure);
                    $values['IndoorSpecificHumidity'] = $indoor_specific_hum;
                }
            }
        }

        if ($outside_specific_hum !== null && $indoor_specific_hum !== null) {
            $reduce_possible = $outside_specific_hum <= ($indoor_specific_hum - 0.8 /* Hysterese */);
            $values['ReduceHumidityPossible'] = $reduce_possible;
        }

        // Schimmel: Außentemperatur, Innentemperatur und -feuchte genügen (keine Außenfeuchte nötig)
        if ($thermal_resistance > 0 && $outside_temp !== null && $indoor_temp !== null) {
            $wall_temp = $indoor_temp + ((0.13 / $thermal_resistance) * ($outside_temp - $indoor_temp));
            $values['WallTemperature'] = round($wall_temp, 1);

            if ($indoor_dewpoint !== null) {
                if ($mold_hum_min == 0 || $indoor_hum > $mold_hum_min) {
                    $tdif = $wall_temp - $indoor_dewpoint;
                    if ($tdif > 2) {
                        $mold_risk = self::$RISK_OF_MOLD_NONE;
                    } elseif ($tdif > 1) {
                        $mold_risk = self::$RISK_OF_MOLD_WARN;
                    } else {
                        $mold_risk = self::$RISK_OF_MOLD_ALARM;
                    }
                } else {
                    $mold_risk = self::$RISK_OF_MOLD_NONE;
                }
                $values['RiskOfMold'] = $mold_risk;
            }
        }

        $this->SendDebug(__FUNCTION__, 'values=' . print_r($values, true), 0);
        return $values;
    }

    // Taupunkt berechnen
    //   Quelle: https://www.wetterochs.de/wetter/feuchte.html
    private function CalcDewpoint(float $temp, float $humidity)
    {
        if ($temp > 0) {
            $k2 = 17.62;
            $k3 = 243.12;
        } else {
            $k2 = 22.46;
            $k3 = 272.62;
        }
        $dewpoint = $k3 * (($k2 * $temp) / ($k3 + $temp) + log($humidity / 100));
        $dewpoint = $dewpoint / (($k2 * $k3) / ($k3 + $temp) - log($humidity / 100));
        $dewpoint = round($dewpoint, 1);
        return $dewpoint;
    }

    // relative Luffeuchtigkeit in absolute Feuchte umrechnen
    //   Quelle: https://www.wetterochs.de/wetter/feuchte.html
    private function CalcAbsoluteHumidity(float $temp, float $humidity)
    {
        if ($temp >= 0) {
            $a = 7.5;
            $b = 237.3;
        } else {
            $a = 7.6;
            $b = 240.7;
        }

        $R = 8314.3; // universelle Gaskonstante in J/(kmol*K)
        $mw = 18.016; // Molekulargewicht des Wasserdampfes in kg/kmol

        // Sättigungsdamphdruck in hPa
        $SDD = 6.1078 * pow(10, (($a * $temp) / ($b + $temp)));

        // Dampfdruck in hPa
        $DD = $humidity / 100 * $SDD;

        $v = log10($DD / 6.1078);

        // Taupunkttemperatur in °C
        $TD = $b * $v / ($a - $v);

        // Temperatur in Kelvin
        $TK = $temp + 273.15;

        // absolute Feuchte in g Wasserdampf pro m³ Luft
        $AF = pow(10, 5) * $mw / $R * $DD / $TK;
        $AF = round($AF * 10) / 10; // auf eine NK runden

        return $AF;
    }

    // relative Luffeuchtigkeit in spezifische Feuchte umrechnen
    //   Quelle: https://www.geo.fu-berlin.de/met/service/wetterdaten/luftfeuchtigkeit.html
    //           https://www.cactus2000.de/de/unit/masshum.shtml
    private function CalcSpecificHumidity(float $temp, float $humidity, float $pressure)
    {
        if ($temp >= 0) {
            $a = 7.5;
            $b = 237.3;
        } else {
            $a = 7.6;
            $b = 240.7;
        }

        $R = 8314.3; // universelle Gaskonstante in J/(kmol*K)
        $mw = 18.016; // Molekulargewicht des Wasserdampfes in kg/kmol

        // Sättigungsdamphdruck in hPa
        $SDD = 6.1078 * pow(10, (($a * $temp) / ($b + $temp)));

        // Dampfdruck in hPa
        $DD = $humidity / 100 * $SDD;

        // Spezifische Feuchte in g/kg feuchte Luft
        // Gewicht des Wasserdampfes, der in 1kg feuchter Luft enthalten ist.
        $SF = 0.622 * $DD / ($pressure - 0.378 * $DD) * 1000;
        $SF = round($SF * 100) / 100; // auf zwei NK runden
        return $SF;
    }
}
