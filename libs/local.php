<?php

declare(strict_types=1);

trait VentilationMonitoringLocalLib
{
    private function GetFormStatus()
    {
        $formStatus = $this->GetCommonFormStatus();

        return $formStatus;
    }

    public static $STATUS_INVALID = 0;
    public static $STATUS_VALID = 1;
    public static $STATUS_RETRYABLE = 2;

    private function CheckStatus()
    {
        switch ($this->GetStatus()) {
            case IS_ACTIVE:
                $class = self::$STATUS_VALID;
                break;
            default:
                $class = self::$STATUS_INVALID;
                break;
        }

        return $class;
    }

    public static $CLOSURE_STATE_CLOSE = 0;
    public static $CLOSURE_STATE_TILT = 1;
    public static $CLOSURE_STATE_OPEN = 2;

    public static $RISK_OF_MOLD_NONE = 0;
    public static $RISK_OF_MOLD_WARN = 1;
    public static $RISK_OF_MOLD_ALARM = 2;

    // Definition der Variablenprofile des Moduls (auch Grundlage der Darstellungen)
    private function ModuleVarProfile(string $ident)
    {
        switch ($ident) {
            case 'VentilationMonitoring.ReduceHumidityPossible':
                // Lüften sinnvoll: ja grün, nein rot (Hintergrundfarbe)
                $associations = [
                    ['Wert' => false, 'Name' => $this->Translate('No'), 'Farbe' => 0xFF0000],
                    ['Wert' => true, 'Name' => $this->Translate('Yes'), 'Farbe' => 0x228B22],
                ];
                $def = [
                    'varType'      => VARIABLETYPE_BOOLEAN,
                    'suffix'       => '',
                    'min'          => 0,
                    'max'          => 0,
                    'stepSize'     => 0,
                    'digits'       => 0,
                    'icon'         => '',
                    'associations' => $associations,
                ];
                break;
            case 'VentilationMonitoring.YesNo':
                $associations = [
                    ['Wert' => false, 'Name' => $this->Translate('No'), 'Farbe' => -1],
                    ['Wert' => true, 'Name' => $this->Translate('Yes'), 'Farbe' => -1],
                ];
                $def = [
                    'varType'      => VARIABLETYPE_BOOLEAN,
                    'suffix'       => '',
                    'min'          => 0,
                    'max'          => 0,
                    'stepSize'     => 0,
                    'digits'       => 0,
                    'icon'         => '',
                    'associations' => $associations,
                ];
                break;
            case 'VentilationMonitoring.ClosureState':
                $associations = [
                    ['Wert' => self::$CLOSURE_STATE_CLOSE, 'Name' => $this->Translate('Close'), 'Farbe' => -1],
                    ['Wert' => self::$CLOSURE_STATE_TILT, 'Name' => $this->Translate('Tilt'), 'Farbe' => -1],
                    ['Wert' => self::$CLOSURE_STATE_OPEN, 'Name' => $this->Translate('Open'), 'Farbe' => -1],
                ];
                $def = [
                    'varType'      => VARIABLETYPE_INTEGER,
                    'suffix'       => '',
                    'min'          => 0,
                    'max'          => 0,
                    'stepSize'     => 0,
                    'digits'       => 0,
                    'icon'         => '',
                    'associations' => $associations,
                ];
                break;
            case 'VentilationMonitoring.RiskOfMold':
                $associations = [
                    ['Wert' => self::$RISK_OF_MOLD_NONE, 'Name' => $this->Translate('None'), 'Farbe' => -1],
                    ['Wert' => self::$RISK_OF_MOLD_WARN, 'Name' => $this->Translate('Warning'), 'Farbe' => -1],
                    ['Wert' => self::$RISK_OF_MOLD_ALARM, 'Name' => $this->Translate('Alarm'), 'Farbe' => -1],
                ];
                $def = [
                    'varType'      => VARIABLETYPE_INTEGER,
                    'suffix'       => '',
                    'min'          => 0,
                    'max'          => 0,
                    'stepSize'     => 0,
                    'digits'       => 0,
                    'icon'         => '',
                    'associations' => $associations,
                ];
                break;
            case 'VentilationMonitoring.AbsoluteHumidity':
                $def = [
                    'varType'      => VARIABLETYPE_FLOAT,
                    'suffix'       => ' g/m³',
                    'min'          => 0,
                    'max'          => 0,
                    'stepSize'     => 0,
                    'digits'       => 0,
                    'icon'         => 'Drops',
                    'associations' => [],
                ];
                break;
            case 'VentilationMonitoring.SpecificHumidity':
                $def = [
                    'varType'      => VARIABLETYPE_FLOAT,
                    'suffix'       => ' g/kg',
                    'min'          => 0,
                    'max'          => 0,
                    'stepSize'     => 0,
                    'digits'       => 0,
                    'icon'         => 'Drops',
                    'associations' => [],
                ];
                break;
            case 'VentilationMonitoring.Dewpoint':
                $def = [
                    'varType'       => VARIABLETYPE_FLOAT,
                    'suffix'        => ' °C',
                    'min'           => 0,
                    'max'           => 30,
                    'stepSize'      => 0,
                    'digits'        => 0,
                    'icon'          => 'Drops',
                    'associations'  => [],
                    'negativeColor' => false, // Taupunkt außen ist oft negativ
                ];
                break;
            default:
                $def = false;
                break;
        }
        return $def;
    }

    private function ModuleVarProfileNames()
    {
        return [
            'VentilationMonitoring.ReduceHumidityPossible',
            'VentilationMonitoring.YesNo',
            'VentilationMonitoring.ClosureState',
            'VentilationMonitoring.RiskOfMold',
            'VentilationMonitoring.AbsoluteHumidity',
            'VentilationMonitoring.SpecificHumidity',
            'VentilationMonitoring.Dewpoint',
        ];
    }

    private function InstallVarProfiles(bool $reInstall = false)
    {
        if ($reInstall) {
            $this->SendDebug(__FUNCTION__, 'reInstall=' . $this->bool2str($reInstall), 0);
        }

        $idents = $this->ModuleVarProfileNames();
        foreach ($idents as $ident) {
            $def = $this->ModuleVarProfile($ident);
            $this->CreateVarProfile($ident, $def['varType'], $def['suffix'], $def['min'], $def['max'], $def['stepSize'], $def['digits'], $def['icon'], $def['associations'], $reInstall);
        }
    }

    // Darstellung statt Variablenprofil (aufgerufen von CommonMaintainVariable(), nur wenn Darstellungen gewählt sind)
    private function ModuleMaintainVariable(string $ident, string $profile, bool $withAction)
    {
        $def = $this->ModuleVarProfile($profile);
        if ($def == false) {
            return null;
        }
        return $this->VarProfile2Presentation($def, $withAction);
    }

    public static $TIMEUNIT_SECONDS = 0;
    public static $TIMEUNIT_MINUTES = 1;
    public static $TIMEUNIT_HOURS = 2;
    public static $TIMEUNIT_DAYS = 3;

    private function GetTimeunitAsOptions()
    {
        return [
            [
                'value'   => self::$TIMEUNIT_SECONDS,
                'caption' => $this->Translate('Seconds'),
            ],
            [
                'value'   => self::$TIMEUNIT_MINUTES,
                'caption' => $this->Translate('Minutes'),
            ],
            [
                'value'   => self::$TIMEUNIT_HOURS,
                'caption' => $this->Translate('Hours'),
            ],
            [
                'value'   => self::$TIMEUNIT_DAYS,
                'caption' => $this->Translate('Days'),
            ],
        ];
    }

    private function CalcByTimeunit(int $unit, int $val)
    {
        switch ($unit) {
            case self::$TIMEUNIT_SECONDS:
                $mul = 1;
                break;
            case self::$TIMEUNIT_MINUTES:
                $mul = 60;
                break;
            case self::$TIMEUNIT_HOURS:
                $mul = 60 * 60;
                break;
            case self::$TIMEUNIT_DAYS:
                $mul = 60 * 60 * 24;
                break;
            default:
                $mul = 0;
                break;
        }
        return $val * $mul;
    }

    private function Timeunit2Suffix(int $unit)
    {
        switch ($unit) {
            case self::$TIMEUNIT_SECONDS:
                $s = 's';
                break;
            case self::$TIMEUNIT_MINUTES:
                $s = 'm';
                break;
            case self::$TIMEUNIT_HOURS:
                $s = 'h';
                break;
            case self::$TIMEUNIT_DAYS:
                $s = 'd';
                break;
            default:
                $s = '';
                break;
        }
        return $s;
    }
}
