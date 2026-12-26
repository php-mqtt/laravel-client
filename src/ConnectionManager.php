<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Arr;
use PhpMqtt\Client\Contracts\MqttClient as MqttClientContract;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\ConnectionNotAvailableException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\ProtocolNotSupportedException;
use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\UserProperty;
use PhpMqtt\Client\WillOptions;

/**
 * Manages the MQTT connections of the application.
 *
 * @package PhpMqtt\Client
 */
class ConnectionManager
{
    private Application $application;
    private array $config;
    private string $defaultConnection;

    /** @var MqttClientContract[] */
    private array $connections = [];

    /**
     * ConnectionManager constructor.
     *
     * @param Application $application
     * @param array       $config
     */
    public function __construct(Application $application, array $config)
    {
        $this->application       = $application;
        $this->config            = $config;
        $this->defaultConnection = Arr::get($config, 'default_connection', 'default');
    }

    /**
     * Gets the connection with the specified name.
     *
     * @param string|null $name
     * @return MqttClientContract
     * @throws BindingResolutionException
     * @throws ConfigurationInvalidException
     * @throws ConnectingToBrokerFailedException
     * @throws ConnectionNotAvailableException
     * @throws ProtocolNotSupportedException
     */
    public function connection(?string $name = null): MqttClientContract
    {
        if ($name === null) {
            $name = $this->defaultConnection;
        }

        // Remove the connection if it is in a disconnected state.
        // Doing this instead of simply reconnecting ensures the caller will get a fresh connection.
        if (array_key_exists($name, $this->connections) && !$this->connections[$name]->isConnected()) {
            unset($this->connections[$name]);
        }

        if (!array_key_exists($name, $this->connections)) {
            $this->connections[$name] = $this->createConnection($name);
        }

        return $this->connections[$name];
    }

    /**
     * Closes the given connection if opened.
     *
     * @param string|null $connection
     * @throws DataTransferException
     */
    public function disconnect(?string $connection = null): void
    {
        if ($connection === null) {
            $connection = $this->defaultConnection;
        }

        if (array_key_exists($connection, $this->connections)) {
            $this->connections[$connection]->disconnect();
            unset($this->connections[$connection]);
        }
    }

    /**
     * Publishes a message on the given connection. The QoS level will be 0.
     *
     * @param string      $topic
     * @param string      $message
     * @param bool        $retain
     * @param string|null $connection
     * @throws BindingResolutionException
     * @throws ConfigurationInvalidException
     * @throws ConnectingToBrokerFailedException
     * @throws ConnectionNotAvailableException
     * @throws DataTransferException
     * @throws ProtocolNotSupportedException
     * @throws RepositoryException
     */
    public function publish(string $topic, string $message, bool $retain = false, ?string $connection = null): void
    {
        $client = $this->connection($connection);

        $client->publish($topic, $message, QualityOfService::AT_MOST_ONCE, $retain);
    }

    /**
     * Creates a new MQTT client and connects to the specified server.
     *
     * @param string $name
     * @return MqttClientContract
     * @throws BindingResolutionException
     * @throws ConfigurationInvalidException
     * @throws ConnectingToBrokerFailedException
     * @throws ConnectionNotAvailableException
     * @throws ProtocolNotSupportedException
     */
    protected function createConnection(string $name): MqttClientContract
    {
        $config = Arr::get($this->config, "connections.{$name}");

        if ($config === null) {
            throw new ConnectionNotAvailableException($name);
        }

        $host           = (string) Arr::get($config, 'host');
        $port           = (int) Arr::get($config, 'port', 1883);
        $clientIdValue  = Arr::get($config, 'client_id');
        $clientId       = $clientIdValue === null ? null : (string) $clientIdValue;
        $cleanSession   = (bool) Arr::get($config, 'use_clean_session', true);
        $repository     = Arr::get($config, 'repository', Repository::class);
        $loggingEnabled = (bool) Arr::get($config, 'enable_logging', true);
        $logChannel     = Arr::get($config, 'log_channel', null);

        [$isMqtt5, $mqtt3Protocol] = $this->resolveProtocol(
            Arr::get($config, 'protocol', Mqtt3ProtocolVersion::MQTT_3_1->value)
        );

        $connectionSettingsConfig = Arr::get($config, 'connection_settings', []);

        if (!is_array($connectionSettingsConfig)) {
            $connectionSettingsConfig = [];
        }

        $mqtt5Config = [];
        $settings    = $this->buildConnectionSettings($connectionSettingsConfig, includeLastWill: !$isMqtt5);

        if ($isMqtt5) {
            $mqtt5ConfigValue = Arr::get($connectionSettingsConfig, 'mqtt5', []);
            $mqtt5Config      = is_array($mqtt5ConfigValue) ? $mqtt5ConfigValue : [];

            $settings = $settings->setMqtt5Options(
                $this->buildMqtt5ConnectionOptions($mqtt5Config, $connectionSettingsConfig, $cleanSession)
            );
        }

        $repository = $this->application->make($repository);
        $logger     = null;

        if ($loggingEnabled) {
            $logger = $this->application->make('log');
        }

        if ($logger && $logChannel) {
            $logger = $logger->channel($logChannel);
        }

        if ($isMqtt5) {
            $authenticationHandler = Arr::get($mqtt5Config, 'authentication_handler');

            if ($authenticationHandler !== null && !is_callable($authenticationHandler)) {
                throw new ConfigurationInvalidException('The MQTT 5 authentication handler must be callable.');
            }

            $client = new Mqtt5Client(
                host: $host,
                port: $port,
                clientId: $clientId,
                protocol: Mqtt5ProtocolVersion::MQTT_5_0,
                repository: $repository,
                logger: $logger,
                authenticationHandler: $authenticationHandler,
            );
            $client->connect($settings);

            return $client;
        }

        $client = new Mqtt3Client(
            host: $host,
            port: $port,
            clientId: $clientId,
            protocol: $mqtt3Protocol,
            repository: $repository,
            logger: $logger,
        );
        $client->connect($settings, $cleanSession);

        return $client;
    }

    /**
     * Resolves the configured protocol version into MQTT 5 usage and the MQTT 3 protocol enum.
     *
     * @param mixed $protocol
     * @return array{0: bool, 1: Mqtt3ProtocolVersion|null}
     * @throws ProtocolNotSupportedException
     */
    protected function resolveProtocol(mixed $protocol): array
    {
        if ($protocol instanceof Mqtt5ProtocolVersion) {
            return [true, null];
        }

        if ($protocol instanceof Mqtt3ProtocolVersion) {
            return [false, $protocol];
        }

        $protocol = (string) $protocol;

        if ($protocol === Mqtt5ProtocolVersion::MQTT_5_0->value) {
            return [true, null];
        }

        $mqtt3Protocol = Mqtt3ProtocolVersion::tryFrom($protocol);

        if ($mqtt3Protocol === null) {
            throw new ProtocolNotSupportedException($protocol);
        }

        return [false, $mqtt3Protocol];
    }

    /**
     * Builds the {@see ConnectionSettings} for the connection specified by the given config.
     *
     * @param array $config
     * @param bool  $includeLastWill
     * @return ConnectionSettings
     */
    protected function buildConnectionSettings(array $config, bool $includeLastWill = true): ConnectionSettings
    {
        $settings = (new ConnectionSettings)
            ->setConnectTimeout((int) Arr::get($config, 'connect_timeout', 60))
            ->setSocketTimeout((int) Arr::get($config, 'socket_timeout', 5))
            ->setResendTimeout((int) Arr::get($config, 'resend_timeout', 10))
            ->setKeepAliveInterval((int) Arr::get($config, 'keep_alive_interval', 10))
            ->setUsername(Arr::get($config, 'auth.username'))
            ->setPassword(Arr::get($config, 'auth.password'))
            ->setUseTls((bool) Arr::get($config, 'tls.enabled', false))
            ->setTlsSelfSignedAllowed((bool) Arr::get($config, 'tls.allow_self_signed_certificate', false))
            ->setTlsVerifyPeer((bool) Arr::get($config, 'tls.verify_peer', true))
            ->setTlsVerifyPeerName((bool) Arr::get($config, 'tls.verify_peer_name', true))
            ->setTlsCertificateAuthorityFile(Arr::get($config, 'tls.ca_file'))
            ->setTlsCertificateAuthorityPath(Arr::get($config, 'tls.ca_path'))
            ->setTlsClientCertificateFile(Arr::get($config, 'tls.client_certificate_file'))
            ->setTlsClientCertificateKeyFile(Arr::get($config, 'tls.client_certificate_key_file'))
            ->setTlsClientCertificateKeyPassphrase(Arr::get($config, 'tls.client_certificate_key_passphrase'))
            ->setTlsAlpn(Arr::get($config, 'tls.alpn'))
            ->setReconnectAutomatically((bool) Arr::get($config, 'auto_reconnect.enabled', false))
            ->setMaxReconnectAttempts((int) Arr::get($config, 'auto_reconnect.max_reconnect_attempts', 3))
            ->setDelayBetweenReconnectAttempts((int) Arr::get($config, 'auto_reconnect.delay_between_reconnect_attempts', 0));

        if ($includeLastWill) {
            $settings = $settings
                ->setLastWillTopic(Arr::get($config, 'last_will.topic'))
                ->setLastWillMessage(Arr::get($config, 'last_will.message'))
                ->setLastWillQualityOfService((int) Arr::get($config, 'last_will.quality_of_service', QualityOfService::AT_MOST_ONCE))
                ->setRetainLastWill((bool) Arr::get($config, 'last_will.retain', false));
        }

        return $settings;
    }

    /**
     * Builds the {@see Mqtt5ConnectionOptions} for an MQTT 5 connection.
     *
     * @param array $config
     * @param array $connectionSettingsConfig
     * @param bool  $cleanSession
     * @return Mqtt5ConnectionOptions
     */
    protected function buildMqtt5ConnectionOptions(array $config, array $connectionSettingsConfig, bool $cleanSession): Mqtt5ConnectionOptions
    {
        $will        = Arr::get($config, 'will');
        $willOptions = is_array($will)
            ? $this->buildMqtt5WillOptions($will)
            : $this->buildMqtt5WillOptionsFromLegacyConfig((array) Arr::get($connectionSettingsConfig, 'last_will', []));

        return new Mqtt5ConnectionOptions(
            cleanStart: (bool) Arr::get($config, 'clean_start', $cleanSession),
            sessionExpiryInterval: (int) Arr::get($config, 'session_expiry_interval', 0),
            receiveMaximum: (int) Arr::get($config, 'receive_maximum', 65535),
            maximumPacketSize: (int) Arr::get($config, 'maximum_packet_size', 268_435_455),
            topicAliasMaximum: (int) Arr::get($config, 'topic_alias_maximum', 0),
            requestResponseInformation: (bool) Arr::get($config, 'request_response_information', false),
            requestProblemInformation: (bool) Arr::get($config, 'request_problem_information', true),
            userProperties: $this->buildUserProperties((array) Arr::get($config, 'user_properties', [])),
            authenticationMethod: $this->nullableString(Arr::get($config, 'authentication_method')),
            authenticationData: $this->nullableString(Arr::get($config, 'authentication_data')),
            will: $willOptions,
        );
    }

    /**
     * Builds MQTT 5 will options from the MQTT 5 specific `will` configuration section.
     *
     * @param array $config
     * @return WillOptions
     */
    protected function buildMqtt5WillOptions(array $config): WillOptions
    {
        return new WillOptions(
            topic: (string) Arr::get($config, 'topic'),
            payload: (string) Arr::get($config, 'payload', Arr::get($config, 'message', '')),
            qualityOfService: (int) Arr::get($config, 'quality_of_service', QualityOfService::AT_MOST_ONCE),
            retain: (bool) Arr::get($config, 'retain', false),
            willDelayInterval: (int) Arr::get($config, 'will_delay_interval', 0),
            payloadFormatIndicator: $this->resolvePayloadFormatIndicator(Arr::get($config, 'payload_format_indicator')),
            messageExpiryInterval: $this->nullableInt(Arr::get($config, 'message_expiry_interval')),
            contentType: $this->nullableString(Arr::get($config, 'content_type')),
            responseTopic: $this->nullableString(Arr::get($config, 'response_topic')),
            correlationData: $this->nullableString(Arr::get($config, 'correlation_data')),
            userProperties: $this->buildUserProperties((array) Arr::get($config, 'user_properties', [])),
        );
    }

    /**
     * Builds MQTT 5 will options from the shared `last_will` configuration section.
     *
     * @param array $config
     * @return WillOptions|null
     */
    protected function buildMqtt5WillOptionsFromLegacyConfig(array $config): ?WillOptions
    {
        $topic   = Arr::get($config, 'topic');
        $message = Arr::get($config, 'message');

        if ($topic === null || $topic === '' || $message === null) {
            return null;
        }

        return new WillOptions(
            topic: (string) $topic,
            payload: (string) $message,
            qualityOfService: (int) Arr::get($config, 'quality_of_service', QualityOfService::AT_MOST_ONCE),
            retain: (bool) Arr::get($config, 'retain', false),
        );
    }

    /**
     * Builds MQTT 5 user property value objects from configuration.
     *
     * Supports a list of `['name' => ..., 'value' => ...]` entries as well as a name-to-value map.
     *
     * @param array $config
     * @return UserProperty[]
     */
    protected function buildUserProperties(array $config): array
    {
        $properties = [];

        foreach ($config as $key => $value) {
            if (is_array($value) && array_key_exists('name', $value) && array_key_exists('value', $value)) {
                $properties[] = new UserProperty((string) $value['name'], (string) $value['value']);
            } elseif (is_string($key)) {
                $properties[] = new UserProperty($key, (string) $value);
            }
        }

        return $properties;
    }

    /**
     * Resolves a configured payload format indicator.
     *
     * @param mixed $value
     * @return PayloadFormatIndicator|null
     * @throws ConfigurationInvalidException
     */
    protected function resolvePayloadFormatIndicator(mixed $value): ?PayloadFormatIndicator
    {
        if ($value === null || $value instanceof PayloadFormatIndicator) {
            return $value;
        }

        if (is_string($value) && strtolower($value) === 'utf8') {
            return PayloadFormatIndicator::UTF8;
        }

        throw new ConfigurationInvalidException('The MQTT 5 payload format indicator must be "utf8" or a PayloadFormatIndicator case.');
    }

    /**
     * Casts a configured value to a nullable string.
     *
     * @param mixed $value
     * @return string|null
     */
    protected function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /**
     * Casts a configured value to a nullable integer.
     *
     * @param mixed $value
     * @return int|null
     */
    protected function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
