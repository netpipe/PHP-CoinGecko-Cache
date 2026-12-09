#include <QApplication>
#include <QMainWindow>
#include <QWidget>
#include <QVBoxLayout>
#include <QHBoxLayout>
#include <QComboBox>
#include <QPushButton>
#include <QLabel>
#include <QNetworkAccessManager>
#include <QNetworkRequest>
#include <QNetworkReply>
#include <QJsonDocument>
#include <QJsonObject>
#include <QJsonArray>
#include <QJsonValue>
#include <QJsonParseError>
#include <QUrl>
#include <QUrlQuery>
#include <QDateTime>
#include <QToolTip>
#include <QMouseEvent>
#include <QWheelEvent>
#include <QGraphicsView>
#include <QStatusBar>
#include <QTimer>
#include <QtGlobal>
#include <algorithm>

#include <QtCharts/QChart>
#include <QtCharts/QChartView>
#include <QtCharts/QLineSeries>
#include <QtCharts/QCandlestickSeries>
#include <QtCharts/QCandlestickSet>
#include <QtCharts/QDateTimeAxis>
#include <QtCharts/QValueAxis>

QT_CHARTS_USE_NAMESPACE

/*
    Single-file Qt 5.12 CoinGecko chart app.

    Requires:
        QT += widgets charts network

    Data source:
        CoinGecko API v3

    Optional environment variables:
        COINGECKO_API_KEY     - your CoinGecko API key
        COINGECKO_API_BASE    - default is https://api.coingecko.com/api/v3
*/

struct Candle
{
    qint64 timestamp = 0;
    double open = 0.0;
    double high = 0.0;
    double low = 0.0;
    double close = 0.0;
};

enum class ChartMode
{
    Line,
    Candlestick
};

enum class RequestKind
{
    MarketChart,
    Ohlc
};

static QString apiBaseUrl()
{
    QString base = QStringLiteral("https://api.coingecko.com/api/v3");

    if (qEnvironmentVariableIsSet("COINGECKO_API_BASE")) {
        base = QString::fromLocal8Bit(qgetenv("COINGECKO_API_BASE"));
    }

    if (base.endsWith(QLatin1Char('/'))) {
        base.chop(1);
    }

    return base;
}

static QString apiKey()
{
    if (qEnvironmentVariableIsSet("COINGECKO_API_KEY")) {
        return QString::fromLocal8Bit(qgetenv("COINGECKO_API_KEY"));
    }

    return QString();
}

static QString formatPrice(double price)
{
    int decimals = 2;

    if (price < 0.001) {
        decimals = 8;
    } else if (price < 1.0) {
        decimals = 6;
    }

    return QString::number(price, 'f', decimals);
}

class ChartView : public QChartView
{
    Q_OBJECT

public:
    explicit ChartView(QChart *chart, QWidget *parent = nullptr)
        : QChartView(chart, parent)
    {
        setMouseTracking(true);
        setDragMode(QGraphicsView::NoDrag);
        setRenderHint(QPainter::Antialiasing);
    }

signals:
    void hoverMoved(const QPointF &valuePos, const QPoint &globalPos);
    void resetZoomRequested();

protected:
    void mousePressEvent(QMouseEvent *event) override
    {
        if (event->button() == Qt::LeftButton) {
            m_panning = true;
            m_lastMousePos = event->pos();
            setCursor(Qt::ClosedHandCursor);
            //QToolTip::hide();
            event->accept();
            return;
        }

        QChartView::mousePressEvent(event);
    }

    void mouseMoveEvent(QMouseEvent *event) override
    {
        if (m_panning && (event->buttons() & Qt::LeftButton)) {
            const QPoint delta = event->pos() - m_lastMousePos;

            if (chart()) {
                chart()->scroll(-delta.x(), delta.y());
            }

            m_lastMousePos = event->pos();
            //QToolTip::hide();
            event->accept();
            return;
        }

        if (chart() && !chart()->axes().isEmpty()) {
            const QPointF scenePos = mapToScene(event->pos());

            if (chart()->plotArea().contains(scenePos)) {
                const QPointF valuePos = chart()->mapToValue(scenePos);
                emit hoverMoved(valuePos, mapToGlobal(event->pos()));
            }
        }

        QChartView::mouseMoveEvent(event);
    }

    void mouseReleaseEvent(QMouseEvent *event) override
    {
        if (event->button() == Qt::LeftButton) {
            m_panning = false;
            setCursor(Qt::ArrowCursor);
            event->accept();
            return;
        }

        QChartView::mouseReleaseEvent(event);
    }

    void mouseDoubleClickEvent(QMouseEvent *event) override
    {
        Q_UNUSED(event)
        emit resetZoomRequested();
    }

    void wheelEvent(QWheelEvent *event) override
    {
        if (!chart()) {
            event->ignore();
            return;
        }

        if (event->angleDelta().y() > 0) {
            chart()->zoom(1.15);
        } else {
            chart()->zoom(1.0 / 1.15);
        }

        event->accept();
    }

    void leaveEvent(QEvent *event) override
    {
        //QToolTip::hide();
        QChartView::leaveEvent(event);
    }

private:
    bool m_panning = false;
    QPoint m_lastMousePos;
};

class MainWindow : public QMainWindow
{
    Q_OBJECT

public:
    explicit MainWindow(QWidget *parent = nullptr)
        : QMainWindow(parent)
    {
        setWindowTitle(QStringLiteral("CoinGecko Chart"));

        m_net = new QNetworkAccessManager(this);

        m_chart = new QChart();
        m_chart->setAnimationOptions(QChart::NoAnimation);
        m_chart->legend()->hide();

        m_chartView = new ChartView(m_chart);

        m_coinCombo = new QComboBox();
        m_coinCombo->addItem(QStringLiteral("Bitcoin"), QStringLiteral("bitcoin"));
        m_coinCombo->addItem(QStringLiteral("Litecoin"), QStringLiteral("litecoin"));
        m_coinCombo->addItem(QStringLiteral("Dogecoin"), QStringLiteral("dogecoin"));

        m_currencyCombo = new QComboBox();
        m_currencyCombo->addItem(QStringLiteral("USD"), QStringLiteral("usd"));
        m_currencyCombo->addItem(QStringLiteral("CAD"), QStringLiteral("cad"));

        m_daysCombo = new QComboBox();
        m_daysCombo->addItem(QStringLiteral("1 day"), 1);
        m_daysCombo->addItem(QStringLiteral("7 days"), 7);
        m_daysCombo->addItem(QStringLiteral("30 days"), 30);
        m_daysCombo->addItem(QStringLiteral("90 days"), 90);
        m_daysCombo->addItem(QStringLiteral("365 days"), 365);
        m_daysCombo->setCurrentIndex(1);

        m_typeCombo = new QComboBox();
        m_typeCombo->addItem(QStringLiteral("Line"), QStringLiteral("line"));
        m_typeCombo->addItem(QStringLiteral("Candlestick"), QStringLiteral("candle"));

        m_refreshButton = new QPushButton(QStringLiteral("Refresh"));
        m_zoomInButton = new QPushButton(QStringLiteral("+"));
        m_zoomOutButton = new QPushButton(QStringLiteral("-"));
        m_resetZoomButton = new QPushButton(QStringLiteral("Reset Zoom"));

        m_zoomInButton->setFixedWidth(36);
        m_zoomOutButton->setFixedWidth(36);

        m_statusLabel = new QLabel(QStringLiteral("Ready"));

        QWidget *central = new QWidget();
        QVBoxLayout *rootLayout = new QVBoxLayout(central);

        QHBoxLayout *controls = new QHBoxLayout();

        controls->addWidget(new QLabel(QStringLiteral("Coin")));
        controls->addWidget(m_coinCombo);

        controls->addWidget(new QLabel(QStringLiteral("Currency")));
        controls->addWidget(m_currencyCombo);

        controls->addWidget(new QLabel(QStringLiteral("Range")));
        controls->addWidget(m_daysCombo);

        controls->addWidget(new QLabel(QStringLiteral("Chart")));
        controls->addWidget(m_typeCombo);

        controls->addWidget(m_refreshButton);
        controls->addWidget(m_zoomInButton);
        controls->addWidget(m_zoomOutButton);
        controls->addWidget(m_resetZoomButton);

        controls->addStretch();

        rootLayout->addLayout(controls);
        rootLayout->addWidget(m_chartView, 1);
        rootLayout->addWidget(m_statusLabel);

        setCentralWidget(central);

        connect(m_coinCombo, QOverload<int>::of(&QComboBox::currentIndexChanged),
                this, &MainWindow::loadData);

        connect(m_currencyCombo, QOverload<int>::of(&QComboBox::currentIndexChanged),
                this, &MainWindow::loadData);

        connect(m_daysCombo, QOverload<int>::of(&QComboBox::currentIndexChanged),
                this, &MainWindow::loadData);

        connect(m_typeCombo, QOverload<int>::of(&QComboBox::currentIndexChanged),
                this, &MainWindow::loadData);

        connect(m_refreshButton, &QPushButton::clicked,
                this, &MainWindow::loadData);

        connect(m_zoomInButton, &QPushButton::clicked,
                this, &MainWindow::zoomIn);

        connect(m_zoomOutButton, &QPushButton::clicked,
                this, &MainWindow::zoomOut);

        connect(m_resetZoomButton, &QPushButton::clicked,
                this, &MainWindow::resetZoom);

        connect(m_chartView, &ChartView::hoverMoved,
                this, &MainWindow::onHoverMoved);

        connect(m_chartView, &ChartView::resetZoomRequested,
                this, &MainWindow::resetZoom);

        QTimer::singleShot(0, this, &MainWindow::loadData);

        resize(1200, 700);
    }

private slots:
    void loadData()
    {
        if (m_reply) {
            m_reply->disconnect();
            m_reply->abort();
            m_reply->deleteLater();
            m_reply = nullptr;
        }

        m_currentCoinId = m_coinCombo->currentData().toString();
        m_currentCoinName = m_coinCombo->currentText();
        m_currentCurrency = m_currencyCombo->currentData().toString();
        m_days = m_daysCombo->currentData().toInt();

        const QString type = m_typeCombo->currentData().toString();

        if (type == QLatin1String("candle")) {
            m_currentMode = ChartMode::Candlestick;
            m_requestKind = RequestKind::Ohlc;
        } else {
            m_currentMode = ChartMode::Line;
            m_requestKind = RequestKind::MarketChart;
        }

        const QUrl url = buildUrl();

        QNetworkRequest request(url);
        request.setHeader(QNetworkRequest::UserAgentHeader,
                          QStringLiteral("qt5-gecko-chart/1.0"));

        const QString key = apiKey();
        if (!key.isEmpty()) {
            request.setRawHeader("x-cg-demo-api-key", key.toUtf8());
        }

        m_statusLabel->setText(QStringLiteral("Loading %1/%2...")
                                   .arg(m_currentCoinName,
                                        m_currentCurrency.toUpper()));

        m_reply = m_net->get(request);

        connect(m_reply, &QNetworkReply::finished,
                this, &MainWindow::onReplyFinished);
    }

    void onReplyFinished()
    {
        QNetworkReply *reply = qobject_cast<QNetworkReply *>(sender());

        if (!reply) {
            return;
        }

        reply->deleteLater();

        if (reply != m_reply) {
            return;
        }

        m_reply = nullptr;

        if (reply->error() != QNetworkReply::NoError) {
            m_statusLabel->setText(QStringLiteral("Network error: %1")
                                       .arg(reply->errorString()));
            return;
        }

        const int httpStatus =
            reply->attribute(QNetworkRequest::HttpStatusCodeAttribute).toInt();

        const QByteArray body = reply->readAll();

        if (httpStatus != 200) {
            m_statusLabel->setText(QStringLiteral("HTTP error %1: %2")
                                       .arg(httpStatus)
                                       .arg(QString::fromUtf8(body).left(200)));
            return;
        }

        QJsonParseError parseError;
        const QJsonDocument doc = QJsonDocument::fromJson(body, &parseError);

        if (parseError.error != QJsonParseError::NoError) {
            m_statusLabel->setText(QStringLiteral("JSON parse error: %1")
                                       .arg(parseError.errorString()));
            return;
        }

        if (m_requestKind == RequestKind::MarketChart) {
            parseMarketChart(doc);
        } else {
            parseOhlc(doc);
        }
    }

    void onHoverMoved(const QPointF &valuePos, const QPoint &globalPos)
    {
        if (m_currentMode == ChartMode::Line) {
            if (m_linePoints.isEmpty()) {
                return;
            }

            const qint64 ts = static_cast<qint64>(valuePos.x());
            const int index = nearestLineIndex(ts);

            if (index < 0 || index >= m_linePoints.size()) {
                return;
            }

            const QPair<qint64, double> point = m_linePoints.at(index);

            const QString dateTime =
                QDateTime::fromMSecsSinceEpoch(point.first)
                    .toString(QStringLiteral("yyyy-MM-dd hh:mm"));

            const QString priceText = formatPrice(point.second);

            const QString tooltip =
                QStringLiteral("<b>%1</b><br>%2: %3 %4")
                    .arg(dateTime,
                         m_currentCoinName,
                         priceText,
                         m_currentCurrency.toUpper());

            QToolTip::showText(globalPos, tooltip, this);

            m_statusLabel->setText(QStringLiteral("%1 | %2 %3")
                                       .arg(dateTime,
                                            priceText,
                                            m_currentCurrency.toUpper()));
        } else {
            if (m_candles.isEmpty()) {
                return;
            }

            const qint64 ts = static_cast<qint64>(valuePos.x());
            const int index = nearestCandleIndex(ts);

            if (index < 0 || index >= m_candles.size()) {
                return;
            }

            const Candle candle = m_candles.at(index);

            const QString dateTime =
                QDateTime::fromMSecsSinceEpoch(candle.timestamp)
                    .toString(QStringLiteral("yyyy-MM-dd hh:mm"));

            const QString tooltip =
                QStringLiteral(
                    "<b>%1</b><br>"
                    "Open: %2<br>"
                    "High: %3<br>"
                    "Low: %4<br>"
                    "Close: %5 %6")
                    .arg(dateTime)
                    .arg(formatPrice(candle.open))
                    .arg(formatPrice(candle.high))
                    .arg(formatPrice(candle.low))
                    .arg(formatPrice(candle.close))
                    .arg(m_currentCurrency.toUpper());

            QToolTip::showText(globalPos, tooltip, this);

            m_statusLabel->setText(QStringLiteral("%1 | O:%2 H:%3 L:%4 C:%5 %6")
                                       .arg(dateTime)
                                       .arg(formatPrice(candle.open))
                                       .arg(formatPrice(candle.high))
                                       .arg(formatPrice(candle.low))
                                       .arg(formatPrice(candle.close))
                                       .arg(m_currentCurrency.toUpper()));
        }
    }

    void resetZoom()
    {
        if (!m_axisX || !m_axisY) {
            return;
        }

        m_axisX->setRange(
            QDateTime::fromMSecsSinceEpoch(m_initialMinTime),
            QDateTime::fromMSecsSinceEpoch(m_initialMaxTime));

        m_axisY->setRange(m_initialMinPrice, m_initialMaxPrice);
    }

    void zoomIn()
    {
        if (m_chart) {
            m_chart->zoom(1.2);
        }
    }

    void zoomOut()
    {
        if (m_chart) {
            m_chart->zoom(1.0 / 1.2);
        }
    }

private:
    QUrl buildUrl() const
    {
        QUrl url;
        QUrlQuery query;

        query.addQueryItem(QStringLiteral("vs_currency"), m_currentCurrency);
        query.addQueryItem(QStringLiteral("days"), QString::number(m_days));

        if (m_requestKind == RequestKind::MarketChart) {
            url.setUrl(QStringLiteral("%1/coins/%2/market_chart")
                           .arg(apiBaseUrl(), m_currentCoinId));

            // For 1 day, request hourly resolution where possible.
            if (m_days == 1) {
                query.addQueryItem(QStringLiteral("interval"),
                                        QStringLiteral("hourly"));
            }
        } else {
            url.setUrl(QStringLiteral("%1/coins/%2/ohlc")
                           .arg(apiBaseUrl(), m_currentCoinId));
        }

        url.setQuery(query);
        return url;
    }

    void parseMarketChart(const QJsonDocument &doc)
    {
        if (!doc.isObject()) {
            m_statusLabel->setText(QStringLiteral("Unexpected market chart response."));
            return;
        }

        const QJsonObject root = doc.object();
        const QJsonArray prices = root.value(QStringLiteral("prices")).toArray();

        QVector<QPair<qint64, double>> points;
        points.reserve(prices.size());

        for (const QJsonValue &value : prices) {
            const QJsonArray item = value.toArray();

            if (item.size() < 2) {
                continue;
            }

            const qint64 timestamp = static_cast<qint64>(item.at(0).toDouble());
            const double price = item.at(1).toDouble();

            points.append(qMakePair(timestamp, price));
        }

        if (points.isEmpty()) {
            m_statusLabel->setText(QStringLiteral("No market chart data returned."));
            return;
        }

        std::sort(points.begin(),
                  points.end(),
                  [](const QPair<qint64, double> &a,
                     const QPair<qint64, double> &b) {
                      return a.first < b.first;
                  });

        m_linePoints = points;
        m_candles.clear();
        m_currentMode = ChartMode::Line;

        applyLineData();

        m_statusLabel->setText(QStringLiteral("Loaded %1 line points.")
                                   .arg(m_linePoints.size()));
    }

    void parseOhlc(const QJsonDocument &doc)
    {
        if (!doc.isArray()) {
            m_statusLabel->setText(QStringLiteral("Unexpected OHLC response."));
            return;
        }

        const QJsonArray root = doc.array();

        QVector<Candle> candles;
        candles.reserve(root.size());

        for (const QJsonValue &value : root) {
            const QJsonArray item = value.toArray();

            if (item.size() < 5) {
                continue;
            }

            Candle candle;

            candle.timestamp = static_cast<qint64>(item.at(0).toDouble());
            candle.open = item.at(1).toDouble();
            candle.high = item.at(2).toDouble();
            candle.low = item.at(3).toDouble();
            candle.close = item.at(4).toDouble();

            candles.append(candle);
        }

        if (candles.isEmpty()) {
            m_statusLabel->setText(QStringLiteral("No OHLC data returned."));
            return;
        }

        std::sort(candles.begin(),
                  candles.end(),
                  [](const Candle &a, const Candle &b) {
                      return a.timestamp < b.timestamp;
                  });

        m_candles = candles;
        m_linePoints.clear();
        m_currentMode = ChartMode::Candlestick;

        applyCandleData();

        m_statusLabel->setText(QStringLiteral("Loaded %1 candles.")
                                   .arg(m_candles.size()));
    }

    void clearChart()
    {
        const auto seriesList = m_chart->series();

        for (QAbstractSeries *series : seriesList) {
            m_chart->removeSeries(series);
            series->deleteLater();
        }

        const auto axisList = m_chart->axes();

        for (QAbstractAxis *axis : axisList) {
            m_chart->removeAxis(axis);
            axis->deleteLater();
        }

        m_axisX = nullptr;
        m_axisY = nullptr;
    }

    void applyLineData()
    {
        clearChart();

        if (m_linePoints.isEmpty()) {
            return;
        }

        QLineSeries *series = new QLineSeries();
        series->setName(QStringLiteral("%1/%2")
                            .arg(m_currentCoinName, m_currentCurrency.toUpper()));
        series->setPointsVisible(false);

        qint64 minTime = m_linePoints.first().first;
        qint64 maxTime = m_linePoints.last().first;

        double minPrice = m_linePoints.first().second;
        double maxPrice = minPrice;

        for (const QPair<qint64, double> &point : m_linePoints) {
            series->append(static_cast<qreal>(point.first),
                           static_cast<qreal>(point.second));

            minTime = qMin(minTime, point.first);
            maxTime = qMax(maxTime, point.first);
            minPrice = qMin(minPrice, point.second);
            maxPrice = qMax(maxPrice, point.second);
        }

        m_chart->addSeries(series);

        setupAxes(series, minTime, maxTime, minPrice, maxPrice);

        const QString modeText = QStringLiteral("Line");

        m_chart->setTitle(QStringLiteral("%1/%2 %3 - %4 days")
                              .arg(m_currentCoinName,
                                   m_currentCurrency.toUpper(),
                                   modeText)
                              .arg(m_days));
    }

    void applyCandleData()
    {
        clearChart();

        if (m_candles.isEmpty()) {
            return;
        }

        QCandlestickSeries *series = new QCandlestickSeries();
        series->setName(QStringLiteral("%1/%2")
                            .arg(m_currentCoinName, m_currentCurrency.toUpper()));

        series->setIncreasingColor(QColor(QStringLiteral("#16a34a")));
        series->setDecreasingColor(QColor(QStringLiteral("#dc2626")));

        qint64 minTime = m_candles.first().timestamp;
        qint64 maxTime = m_candles.last().timestamp;

        double minPrice = m_candles.first().low;
        double maxPrice = m_candles.first().high;

        for (const Candle &candle : m_candles) {
            QCandlestickSet *set =
                new QCandlestickSet(candle.open,
                                    candle.high,
                                    candle.low,
                                    candle.close,
                                    static_cast<qreal>(candle.timestamp));

            series->append(set);

            minTime = qMin(minTime, candle.timestamp);
            maxTime = qMax(maxTime, candle.timestamp);
            minPrice = qMin(minPrice, candle.low);
            maxPrice = qMax(maxPrice, candle.high);
        }

        m_chart->addSeries(series);

        setupAxes(series, minTime, maxTime, minPrice, maxPrice);

        const QString modeText = QStringLiteral("Candlestick");

        m_chart->setTitle(QStringLiteral("%1/%2 %3 - %4 days")
                              .arg(m_currentCoinName,
                                   m_currentCurrency.toUpper(),
                                   modeText)
                              .arg(m_days));
    }

    void setupAxes(QAbstractSeries *series,
                   qint64 minTime,
                   qint64 maxTime,
                   double minPrice,
                   double maxPrice)
    {
        if (!series) {
            return;
        }

        const qint64 timeSpan = qMax<qint64>(1, maxTime - minTime);
        const qint64 timePad = qMax<qint64>(1, timeSpan / 40);

        const double priceSpan = maxPrice - minPrice;
        const double pricePad =
            (priceSpan > 0.0)
                ? (priceSpan * 0.08)
                : qMax(0.01, qAbs(maxPrice) * 0.01);

        m_initialMinTime = minTime - timePad;
        m_initialMaxTime = maxTime + timePad;
        m_initialMinPrice = minPrice - pricePad;
        m_initialMaxPrice = maxPrice + pricePad;

        m_axisX = new QDateTimeAxis();
        m_axisY = new QValueAxis();

        QString dateFormat;

        if (m_days <= 1) {
            dateFormat = QStringLiteral("hh:mm");
        } else if (m_days <= 31) {
            dateFormat = QStringLiteral("MMM dd");
        } else {
            dateFormat = QStringLiteral("MMM dd yyyy");
        }

        int priceDecimals = 2;

        if (m_initialMaxPrice < 0.001) {
            priceDecimals = 8;
        } else if (m_initialMaxPrice < 1.0) {
            priceDecimals = 6;
        }

        m_axisX->setFormat(dateFormat);
        m_axisX->setTitleText(QStringLiteral("Time"));

        m_axisY->setLabelFormat(QStringLiteral("%.%1f").arg(priceDecimals));
        m_axisY->setTitleText(QStringLiteral("Price (%1)")
                                  .arg(m_currentCurrency.toUpper()));

        m_chart->addAxis(m_axisX, Qt::AlignBottom);
        m_chart->addAxis(m_axisY, Qt::AlignLeft);

        series->attachAxis(m_axisX);
        series->attachAxis(m_axisY);

        resetZoom();
    }

    int nearestLineIndex(qint64 timestamp) const
    {
        if (m_linePoints.isEmpty()) {
            return -1;
        }

        int lo = 0;
        int hi = m_linePoints.size() - 1;

        while (lo <= hi) {
            const int mid = lo + (hi - lo) / 2;

            if (m_linePoints.at(mid).first < timestamp) {
                lo = mid + 1;
            } else {
                hi = mid - 1;
            }
        }

        if (lo >= m_linePoints.size()) {
            lo = m_linePoints.size() - 1;
        }

        if (lo > 0) {
            const qint64 prevDiff = timestamp - m_linePoints.at(lo - 1).first;
            const qint64 nextDiff = m_linePoints.at(lo).first - timestamp;

            if (prevDiff < nextDiff) {
                --lo;
            }
        }

        return lo;
    }

    int nearestCandleIndex(qint64 timestamp) const
    {
        if (m_candles.isEmpty()) {
            return -1;
        }

        int lo = 0;
        int hi = m_candles.size() - 1;

        while (lo <= hi) {
            const int mid = lo + (hi - lo) / 2;

            if (m_candles.at(mid).timestamp < timestamp) {
                lo = mid + 1;
            } else {
                hi = mid - 1;
            }
        }

        if (lo >= m_candles.size()) {
            lo = m_candles.size() - 1;
        }

        if (lo > 0) {
            const qint64 prevDiff = timestamp - m_candles.at(lo - 1).timestamp;
            const qint64 nextDiff = m_candles.at(lo).timestamp - timestamp;

            if (prevDiff < nextDiff) {
                --lo;
            }
        }

        return lo;
    }

private:
    QNetworkAccessManager *m_net = nullptr;
    QNetworkReply *m_reply = nullptr;

    ChartView *m_chartView = nullptr;
    QChart *m_chart = nullptr;

    QComboBox *m_coinCombo = nullptr;
    QComboBox *m_currencyCombo = nullptr;
    QComboBox *m_daysCombo = nullptr;
    QComboBox *m_typeCombo = nullptr;

    QPushButton *m_refreshButton = nullptr;
    QPushButton *m_zoomInButton = nullptr;
    QPushButton *m_zoomOutButton = nullptr;
    QPushButton *m_resetZoomButton = nullptr;

    QLabel *m_statusLabel = nullptr;

    QDateTimeAxis *m_axisX = nullptr;
    QValueAxis *m_axisY = nullptr;

    QVector<QPair<qint64, double>> m_linePoints;
    QVector<Candle> m_candles;

    ChartMode m_currentMode = ChartMode::Line;
    RequestKind m_requestKind = RequestKind::MarketChart;

    QString m_currentCoinId;
    QString m_currentCoinName;
    QString m_currentCurrency;

    int m_days = 7;

    qint64 m_initialMinTime = 0;
    qint64 m_initialMaxTime = 0;

    double m_initialMinPrice = 0.0;
    double m_initialMaxPrice = 0.0;
};

int main(int argc, char *argv[])
{
    QApplication app(argc, argv);

    MainWindow window;
    window.show();

    return app.exec();
}

#include "main.moc"
